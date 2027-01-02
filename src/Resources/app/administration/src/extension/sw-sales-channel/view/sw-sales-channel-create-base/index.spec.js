/**
 * @sw-package discovery
 */

describe('sw-sales-channel-create-base override', () => {
    let override;

    beforeEach(() => {
        const overrideComponent = jest.fn();
        global.Shopware = {
            Component: { override: overrideComponent },
            Utils: { createId: () => 'generated-id' },
        };

        require('./index');

        [[, override]] = overrideComponent.mock.calls;
    });

    afterEach(() => {
        jest.resetModules();
        delete global.Shopware;
    });

    it('prefills a new agentic feed so the scheduled task keeps regenerating it', () => {
        const productExport = {};

        override.methods.prefillAgenticCommerceDefaults.call({ productExport });

        expect(productExport).toEqual({
            fileName: 'agentic-commerce-generated-id.jsonl',
            provider: 'open-ai',
            encoding: 'UTF-8',
            generateByCronjob: true,
            interval: 86400,
        });
    });
});
