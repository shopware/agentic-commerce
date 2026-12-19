/**
 * @sw-package discovery
 */
const register = jest.fn();

global.Shopware = {
    ...global.Shopware,
    Component: { register },
    Context: { app: { config: { version: '' } } },
};

require('./index');

const component = register.mock.calls[0][1];

function createVm(api) {
    const vm = {
        ...component.data(),
        ucpAdminApiService: api,
        $router: { push: jest.fn() },
        $t: (key) => key,
        $tc: (key, count) => `${key}:${count}`,
    };

    Object.entries(component.methods).forEach(([name, method]) => {
        vm[name] = method.bind(vm);
    });
    Object.entries(component.computed).forEach(([name, getter]) => {
        Object.defineProperty(vm, name, { get: getter.bind(vm), configurable: true });
    });

    return vm;
}

const respond = (data) => ({ getSetupOverview: jest.fn(() => Promise.resolve({ data: { data } })) });

describe('swag-agentic-commerce-index', () => {
    it('inlines the hero illustration without loading anything remote', () => {
        const src = createVm(respond({})).heroIllustrationSrc;
        const svg = decodeURIComponent(src.replace('data:image/svg+xml;charset=utf-8,', ''));

        expect(src.startsWith('data:image/svg+xml;charset=utf-8,')).toBe(true);
        expect(svg.startsWith('<svg')).toBe(true);
        expect(svg).not.toMatch(/href="https?:/);
        expect(svg).not.toMatch(/<script/i);
    });

    it('counts the channels with available improvements and offers to review them', async () => {
        const vm = createVm(respond({ status: 'setup_needed', candidates: [{}, {}, {}], needsAttention: [] }));

        await vm.loadOverview();
        vm.openPrepare();

        expect(vm.statusText).toBe('swag-agentic-commerce.overview.statusSetupNeeded:3');
        expect(vm.statusModifier).toBe('attention');
        expect(vm.$router.push).toHaveBeenCalledWith({ name: 'swag.agentic.commerce.prepare' });
    });

    it('reports a ready shop in green', async () => {
        const vm = createVm(respond({ status: 'ready', candidates: [], needsAttention: [] }));

        await vm.loadOverview();

        expect(vm.statusText).toBe('swag-agentic-commerce.overview.statusReady');
        expect(vm.statusModifier).toBe('success');
    });

    it('stays green but counts the channels that could work better when they only have warnings', async () => {
        const vm = createVm(respond({
            status: 'ready',
            candidates: [],
            needsAttention: [
                { findings: [{ severity: 'warning', code: 'signing_keys_expiring' }] },
                { findings: [{ severity: 'warning', code: 'path_prefixed_domain' }] },
            ],
        }));

        await vm.loadOverview();

        expect(vm.statusText).toBe('swag-agentic-commerce.overview.statusReadyWithWarnings:2');
        expect(vm.statusModifier).toBe('success');
    });

    it('turns orange and counts only the channels with errors when one cannot be used', async () => {
        const vm = createVm(respond({
            status: 'ready',
            candidates: [],
            needsAttention: [
                { findings: [{ severity: 'warning', code: 'no_capabilities' }, { severity: 'error', code: 'no_transports' }] },
                { findings: [{ severity: 'warning', code: 'path_prefixed_domain' }] },
            ],
        }));

        await vm.loadOverview();

        expect(vm.statusText).toBe('swag-agentic-commerce.overview.statusBlocked:1');
        expect(vm.statusModifier).toBe('attention');
    });

    it('keeps offering improvements while channels still need preparing, even with errors elsewhere', async () => {
        const vm = createVm(respond({
            status: 'setup_needed',
            candidates: [{}],
            needsAttention: [{ findings: [{ severity: 'error', code: 'no_storefront_domain' }] }],
        }));

        await vm.loadOverview();

        expect(vm.statusText).toBe('swag-agentic-commerce.overview.statusSetupNeeded:1');
        expect(vm.statusModifier).toBe('attention');
    });

    it('shows a neutral note when the shop has no storefront', async () => {
        const vm = createVm(respond({ status: 'no_storefront_channels', candidates: [], needsAttention: [] }));

        await vm.loadOverview();

        expect(vm.statusText).toBe('swag-agentic-commerce.overview.statusNoStorefront');
        expect(vm.statusModifier).toBe('neutral');
    });

    it('offers a retry instead of a status when the overview cannot be loaded', async () => {
        const vm = createVm({ getSetupOverview: jest.fn(() => Promise.reject(new Error('500'))) });

        await vm.loadOverview();

        expect(vm.loadError).toBe(true);
        expect(vm.isLoading).toBe(false);
    });

    it('links a channel that needs attention to its Agentic Commerce tab', () => {
        const vm = createVm(respond({}));

        vm.openSalesChannel('abc');

        expect(vm.$router.push).toHaveBeenCalledWith({ name: 'sw.sales.channel.detail.agenticCommerce', params: { id: 'abc' } });
    });
});
