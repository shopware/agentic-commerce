/**
 * @sw-package discovery
 *
 * syncExportFileName must align the export filename extension and fileFormat with
 * the active provider's registered template, so the feed URL matches the format.
 */

// acme/csv is a provider that does not exist today — included to prove the logic
// is registry-driven, not hardcoded to specific providers or formats.
const TEMPLATE_REGISTRY = {
    openAi: { providerName: 'open-ai', fileFormat: 'jsonl', generateByCronjob: true, interval: 86400 },
    google: { providerName: 'google', fileFormat: 'xml', generateByCronjob: true, interval: 86400 },
    meta: { providerName: 'meta', fileFormat: 'xml', includeVariants: true, generateByCronjob: true, interval: 86400 },
    futureProvider: { providerName: 'acme', fileFormat: 'csv' },
};

// Stub for requiring the override: Utils/Classes only need to exist (read at
// import); syncExportFileName uses Service to resolve the provider's template.
global.Shopware = {
    Component: { override: jest.fn() },
    Service: (name) => (name === 'exportTemplateService'
        ? { getProductExportTemplateRegistry: () => TEMPLATE_REGISTRY }
        : {}),
    Utils: {},
    Classes: {},
    Defaults: {
        productComparisonTypeId: 'product-comparison-type-id',
        storefrontSalesChannelTypeId: 'storefront-type-id',
        apiSalesChannelTypeId: 'api-type-id',
        agenticCommerceTypeId: 'agentic-commerce-type-id',
    },
};

const { swSalesChannelDetailOverride } = require('Resources/extension/sw-sales-channel/page/sw-sales-channel-detail');

const { syncExportFileName, onTemplateModalConfirm } = swSalesChannelDetailOverride.methods;

describe('sw-sales-channel-detail onTemplateModalConfirm', () => {
    function confirmTemplate(templateName, productExport) {
        const context = {
            productExport: { isNew: () => true, ...productExport },
            productComparison: { selectedTemplate: TEMPLATE_REGISTRY[templateName], showTemplateModal: true },
            createNotificationInfo: jest.fn(),
            $t: (key) => key,
        };

        onTemplateModalConfirm.call(context);

        return context.productExport;
    }

    it('applies the Meta template defaults, including variant rows and the daily cronjob', () => {
        expect(confirmTemplate('meta', { provider: 'google', includeVariants: false, generateByCronjob: false, interval: 0 }))
            .toMatchObject({ provider: 'meta', fileFormat: 'xml', includeVariants: true, generateByCronjob: true, interval: 86400 });
    });

    it.each(['google', 'openAi'])('turns variant rows off when switching from Meta to %s', (templateName) => {
        expect(confirmTemplate(templateName, { provider: 'meta', includeVariants: true }).includeVariants).toBe(false);
    });

    it('keeps the merchant variant setting when switching between Google and OpenAI', () => {
        expect(confirmTemplate('openAi', { provider: 'google', includeVariants: true }).includeVariants).toBe(true);
        expect(confirmTemplate('google', { provider: 'open-ai', includeVariants: true }).includeVariants).toBe(true);
    });

    it('keeps the variant setting of an export without a provider', () => {
        expect(confirmTemplate('google', { provider: undefined, includeVariants: true }).includeVariants).toBe(true);
    });

    it('keeps variant rows when the Meta template is applied again', () => {
        expect(confirmTemplate('meta', { provider: 'meta', includeVariants: true }).includeVariants).toBe(true);
    });
});
const { shouldRenderAgenticCommerceTab, shouldRenderAgenticCommerceContent } = swSalesChannelDetailOverride.computed;

describe('sw-sales-channel-detail syncExportFileName', () => {
    it.each([
        ['open-ai', 'jsonl'],
        ['google', 'xml'],
        ['acme', 'csv'],
    ])('aligns the filename extension and fileFormat to the "%s" template (%s)', (provider, fileFormat) => {
        const context = { productExport: { provider, fileName: 'agentic-commerce-abc123.jsonl', fileFormat: 'jsonl' } };

        syncExportFileName.call(context);

        expect(context.productExport.fileName).toBe(`agentic-commerce-abc123.${fileFormat}`);
        expect(context.productExport.fileFormat).toBe(fileFormat);
    });

    it('appends the extension when the filename has none', () => {
        const context = { productExport: { provider: 'google', fileName: 'agentic-commerce-abc123', fileFormat: 'xml' } };

        syncExportFileName.call(context);

        expect(context.productExport.fileName).toBe('agentic-commerce-abc123.xml');
    });

    it('leaves an already-aligned export untouched', () => {
        const context = { productExport: { provider: 'google', fileName: 'feed.xml', fileFormat: 'xml' } };

        syncExportFileName.call(context);

        expect(context.productExport.fileName).toBe('feed.xml');
        expect(context.productExport.fileFormat).toBe('xml');
    });

    it.each([
        ['the provider is empty', { provider: '', fileName: 'feed.jsonl', fileFormat: 'jsonl' }],
        ['the filename is empty', { provider: 'google', fileName: '', fileFormat: 'jsonl' }],
        ['the provider has no registered template', { provider: 'unknown', fileName: 'feed.jsonl', fileFormat: 'jsonl' }],
    ])('makes no change when %s', (_label, productExport) => {
        const context = { productExport: { ...productExport } };

        syncExportFileName.call(context);

        expect(context.productExport.fileName).toBe(productExport.fileName);
        expect(context.productExport.fileFormat).toBe(productExport.fileFormat);
    });
});

describe('sw-sales-channel-detail shouldRenderAgenticCommerceTab', () => {
    it('requires ucp.viewer because the tab reads UCP admin APIs', () => {
        const context = {
            acl: { can: jest.fn(() => false) },
            salesChannel: { typeId: 'storefront-type-id' },
            $route: { params: {} },
            ucpState: { transactional: false },
        };

        expect(shouldRenderAgenticCommerceTab.call(context)).toBe(false);
        expect(context.acl.can).toHaveBeenCalledWith('ucp.viewer');
    });

    it.each([
        ['Storefront', 'storefront-type-id'],
        ['Headless/API', 'api-type-id'],
    ])('renders agentic tab for %s channels when ucp.viewer is granted', (_label, typeId) => {
        const context = {
            acl: { can: jest.fn(() => true) },
            salesChannel: { typeId },
            $route: { params: {} },
            isAgenticCommerce: false,
            ucpState: { transactional: false },
        };

        expect(shouldRenderAgenticCommerceTab.call(context)).toBe(true);
    });

    it.each([
        ['Agentic Commerce', 'agentic-commerce-type-id'],
        ['Product Comparison', 'product-comparison-type-id'],
        ['an unknown', 'unknown-type-id'],
    ])('does not render agentic tab for %s channels', (_label, typeId) => {
        const context = {
            acl: { can: jest.fn(() => true) },
            salesChannel: { typeId },
            $route: { params: {} },
            isAgenticCommerce: false,
            ucpState: { transactional: false },
        };

        expect(shouldRenderAgenticCommerceTab.call(context)).toBe(false);
    });

    it('renders agentic tab for a type the backend resolver classified as transactional', () => {
        const context = {
            acl: { can: jest.fn(() => true) },
            salesChannel: { typeId: 'partner-type-id' },
            $route: { params: {} },
            isAgenticCommerce: false,
            ucpState: { transactional: true },
        };

        expect(shouldRenderAgenticCommerceTab.call(context)).toBe(true);
    });
});

describe('sw-sales-channel-detail shouldRenderAgenticCommerceContent', () => {
    it('renders ordinary Agentic Commerce routes', () => {
        expect(shouldRenderAgenticCommerceContent.call({
            $route: { name: 'sw.sales.channel.detail.base' },
            canViewUcpInsights: false,
            shouldRenderAgenticCommerceTab: false,
        })).toBe(true);
    });

    it('allows UCP Insights only to users with ucp.viewer', () => {
        const context = {
            isAgenticCommerce: true,
            $route: { name: 'sw.sales.channel.detail.productExportInsights' },
            canViewUcpInsights: false,
            shouldRenderAgenticCommerceTab: true,
        };

        expect(shouldRenderAgenticCommerceContent.call(context)).toBe(false);
        expect(shouldRenderAgenticCommerceContent.call({ ...context, canViewUcpInsights: true })).toBe(true);
    });

    it('keeps product-comparison Insights visible without ucp.viewer', () => {
        expect(shouldRenderAgenticCommerceContent.call({
            isAgenticCommerce: false,
            $route: { name: 'sw.sales.channel.detail.productExportInsights' },
            canViewUcpInsights: false,
            shouldRenderAgenticCommerceTab: false,
        })).toBe(true);
    });

    it('hides UCP configuration when the user cannot see the UCP tab', () => {
        expect(shouldRenderAgenticCommerceContent.call({
            isAgenticCommerce: true,
            $route: { name: 'sw.sales.channel.detail.agenticCommerce' },
            canViewUcpInsights: true,
            shouldRenderAgenticCommerceTab: false,
        })).toBe(false);
    });
});
