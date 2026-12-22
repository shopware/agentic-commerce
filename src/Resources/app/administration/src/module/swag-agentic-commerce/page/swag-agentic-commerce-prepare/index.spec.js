/**
 * @sw-package discovery
 */
const register = jest.fn();

global.Shopware = {
    ...global.Shopware,
    Component: { register },
    Context: { app: { config: { version: '' } } },
};

const { PHASE } = require('./index');

const component = register.mock.calls[0][1];

function createVm(api) {
    const vm = {
        ...component.data(),
        ucpAdminApiService: api,
        $router: { push: jest.fn() },
    };

    Object.entries(component.methods).forEach(([name, method]) => {
        vm[name] = method.bind(vm);
    });
    Object.entries(component.computed).forEach(([name, getter]) => {
        Object.defineProperty(vm, name, { get: getter.bind(vm), configurable: true });
    });

    return vm;
}

const candidates = (count) => Array.from({ length: count }, (_, index) => ({
    salesChannelId: `id-${index}`,
    name: `Storefront ${index}`,
    hints: [],
}));

const overview = (list) => Promise.resolve({ data: { data: { candidates: list } } });

const prepared = (ids) => Promise.resolve({
    data: { data: { results: ids.map((id) => ({ salesChannelId: id, status: 'prepared', ucpActive: true, findings: [] })) } },
});

describe('swag-agentic-commerce-prepare', () => {
    it('preselects every channel and writes nothing before the merchant confirms', async () => {
        const api = { getSetupOverview: jest.fn(() => overview(candidates(3))), prepareSalesChannels: jest.fn() };
        const vm = createVm(api);

        await vm.loadCandidates();

        expect(vm.phase).toBe(PHASE.REVIEW);
        expect(vm.selectedIds).toEqual(['id-0', 'id-1', 'id-2']);
        expect(vm.selectedNames).toBe('Storefront 0, Storefront 1, Storefront 2');
        expect(api.prepareSalesChannels).not.toHaveBeenCalled();
    });

    it('says there is nothing to do when every storefront is already AI-ready', async () => {
        const vm = createVm({ getSetupOverview: jest.fn(() => overview([])) });

        await vm.loadCandidates();

        expect(vm.phase).toBe(PHASE.NOTHING_TO_DO);
    });

    it('keeps the selection when the search narrows the list and select-all only touches the visible rows', async () => {
        const vm = createVm({ getSetupOverview: jest.fn(() => overview([
            { salesChannelId: 'a', name: 'Outlet', hints: [] },
            { salesChannelId: 'b', name: 'Storefront', hints: [] },
        ])) });
        await vm.loadCandidates();

        vm.onSearch('store');
        vm.setAllFilteredSelected(false);
        vm.onSearch('');

        expect(vm.selectedIds).toEqual(['a']);
        expect(vm.allFilteredSelected).toBe(false);
    });

    it('sends only the selected channels, ten per request, and shows the success screen', async () => {
        const api = { getSetupOverview: jest.fn(() => overview(candidates(12))), prepareSalesChannels: jest.fn(prepared) };
        const vm = createVm(api);
        await vm.loadCandidates();
        vm.setSelected('id-11', false);

        await vm.improve();

        expect(api.prepareSalesChannels.mock.calls.map(([ids]) => ids.length)).toEqual([10, 1]);
        expect(api.prepareSalesChannels.mock.calls.flatMap(([ids]) => ids)).not.toContain('id-11');
        expect(vm.phase).toBe(PHASE.RESULTS);
        expect(vm.progress).toEqual({ done: 11, total: 11 });
        expect(vm.showSuccessOnly).toBe(true);
    });

    it('stops after a broken request and reports the channels it never sent', async () => {
        const api = {
            getSetupOverview: jest.fn(() => overview(candidates(25))),
            prepareSalesChannels: jest.fn()
                .mockImplementationOnce(prepared)
                .mockImplementationOnce(() => Promise.reject(new Error('timeout'))),
        };
        const vm = createVm(api);
        await vm.loadCandidates();

        await vm.improve();

        expect(api.prepareSalesChannels).toHaveBeenCalledTimes(2);
        expect(vm.applyError).toBe(true);
        expect(vm.unsentIds).toHaveLength(15);
        expect(vm.results).toHaveLength(10);
        expect(vm.showSuccessOnly).toBe(false);
    });

    it('retries only the failed channels and replaces their earlier result', async () => {
        const api = {
            getSetupOverview: jest.fn(() => overview(candidates(2))),
            prepareSalesChannels: jest.fn()
                .mockImplementationOnce(() => Promise.resolve({ data: { data: { results: [
                    { salesChannelId: 'id-0', status: 'prepared', ucpActive: true, findings: [] },
                    { salesChannelId: 'id-1', status: 'failed', ucpActive: true, findings: [{ severity: 'error', code: 'prepare_failed' }] },
                ] } } }))
                .mockImplementationOnce(() => Promise.resolve({ data: { data: { results: [
                    { salesChannelId: 'id-1', status: 'already_active', ucpActive: true, findings: [] },
                ] } } })),
        };
        const vm = createVm(api);
        await vm.loadCandidates();
        await vm.improve();

        expect(vm.failedIds).toEqual(['id-1']);

        await vm.retryFailed();

        expect(api.prepareSalesChannels).toHaveBeenLastCalledWith(['id-1']);
        expect(vm.failedIds).toEqual([]);
        expect(vm.showSuccessOnly).toBe(true);
    });

    it('stops sending when the merchant leaves the page', async () => {
        let leave;
        const api = {
            getSetupOverview: jest.fn(() => overview(candidates(20))),
            prepareSalesChannels: jest.fn((ids) => {
                leave();

                return prepared(ids);
            }),
        };
        const vm = createVm(api);
        leave = () => component.beforeUnmount.call(vm);
        await vm.loadCandidates();

        await vm.improve();

        expect(api.prepareSalesChannels).toHaveBeenCalledTimes(1);
    });
});
