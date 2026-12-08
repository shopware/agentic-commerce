import { satisfies } from 'compare-versions';
import { expect, test } from '@fixtures/AcceptanceTest';
import { advertisedTransports, fetchDiscoveryDocument } from '@services/discovery';
import { MCP_STRUCTURED_CONTENT_REVISION, openMcpSession, STORE_API_MCP_MISSING, toolOutput } from '@services/mcpSession';
import { CHECKOUT_SESSIONS_PATH } from '@services/shoppingRoutes';

/** Every tool of the UCP shopping MCP binding the plugin offers. */
const OFFERED_UCP_SHOPPING_TOOLS = [
    'search_catalog',
    'lookup_catalog',
    'get_product',
    'create_cart',
    'get_cart',
    'update_cart',
    'cancel_cart',
    'create_checkout',
    'get_checkout',
    'update_checkout',
    'complete_checkout',
    'cancel_checkout',
    'get_order',
];

test.describe('MCP transport @UcpProtocol', () => {
    test.beforeEach(({ InstanceMeta }) => {
        test.skip(satisfies(InstanceMeta.version, STORE_API_MCP_MISSING), 'Store API MCP arrived in 6.7.12.0');
    });

    test('the profile advertises the MCP endpoint with the MCP service schema', async ({ TestDataService, browser }) => {
        const ownHostMcpChannel = await TestDataService.createStorefrontSalesChannelOnOwnHost();
        await TestDataService.activateUcp(ownHostMcpChannel.salesChannel.id, { enabledTransports: ['rest', 'mcp'] });

        const { ucp } = await fetchDiscoveryDocument(browser, ownHostMcpChannel.url);

        const mcpServices = Object.values(ucp.services).flat().filter(service => service.transport === 'mcp');
        expect(mcpServices).toEqual([expect.objectContaining({
            endpoint: `${ownHostMcpChannel.url.replace(/\/+$/, '')}/ucp/mcp`,
            schema: `https://ucp.dev/${ucp.version}/services/shopping/mcp.openrpc.json`,
        })]);
    });

    test('the 2026-04-08 profile advertises the MCP route of that version', async ({ TestDataService, browser }) => {
        const ownHostMcpChannel = await TestDataService.createStorefrontSalesChannelOnOwnHost();
        await TestDataService.activateUcp(ownHostMcpChannel.salesChannel.id, { enabledTransports: ['rest', 'mcp'] });

        const { ucp } = await fetchDiscoveryDocument(browser, ownHostMcpChannel.url, '2026-04-08');

        const mcpServices = Object.values(ucp.services).flat().filter(service => service.transport === 'mcp');
        expect(ucp.version).toBe('2026-04-08');
        expect(mcpServices).toEqual([expect.objectContaining({
            endpoint: `${ownHostMcpChannel.url.replace(/\/+$/, '')}/ucp/2026-04-08/mcp`,
        })]);
    });

    test('an initialized session lists the UCP shopping tools', async ({ TestDataService, UcpAgent }) => {
        const mcpChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(mcpChannel.salesChannel.id, { enabledTransports: ['rest', 'mcp'] });
        const mcpSession = await openMcpSession(UcpAgent.at(mcpChannel.url));

        const offeredToolsResponse = await mcpSession.call('tools/list');

        expect(offeredToolsResponse.status(), await offeredToolsResponse.text()).toBe(200);
        const { result: { tools } } = (await offeredToolsResponse.json()) as { result: { tools: { name: string }[] } };
        expect(tools.map(tool => tool.name)).toEqual(expect.arrayContaining(OFFERED_UCP_SHOPPING_TOOLS));
    });

    test('the strict policy accepts a signed MCP request and refuses an unsigned one with 401', async ({ TestDataService, UcpAgent }) => {
        const strictChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(strictChannel.salesChannel.id, { enabledTransports: ['rest', 'mcp'], signaturePolicy: 'strict' });
        const agent = UcpAgent.at(strictChannel.url);
        const initializeRequest = { jsonrpc: '2.0', id: crypto.randomUUID(), method: 'initialize', params: { protocolVersion: '2025-03-26', capabilities: {}, clientInfo: { name: 'ucp-acceptance', version: '1.0.0' } } };

        const signedAcceptance = await agent.rest.send('POST', '/ucp/mcp', { body: initializeRequest });
        expect(signedAcceptance.status(), await signedAcceptance.text()).toBe(200);

        const unsignedRefusal = await agent.unsigned.send('POST', '/ucp/mcp', { body: initializeRequest });
        expect(unsignedRefusal.status(), await unsignedRefusal.text()).toBe(401);
    });

    test('create_checkout with meta and checkout arguments creates the checkout', async ({ TestDataService, UcpAgent }) => {
        const mcpChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(mcpChannel.salesChannel.id, { enabledTransports: ['rest', 'mcp'] });
        const product = await TestDataService.createBasicProduct({ visibilities: [{ salesChannelId: mcpChannel.salesChannel.id, visibility: 30 }] });
        const agent = UcpAgent.at(mcpChannel.url);
        const mcpConnection = await openMcpSession(agent, MCP_STRUCTURED_CONTENT_REVISION);

        const checkoutCreation = await mcpConnection.call('tools/call', {
            name: 'create_checkout',
            arguments: {
                meta: { 'ucp-agent': { profile: agent.identity.profileUrl } },
                checkout: { line_items: [{ item: { id: product.id }, quantity: 1 }] },
            },
        }, { ucpAgentHeader: false, idempotencyKey: false });

        expect(checkoutCreation.status(), await checkoutCreation.text()).toBe(200);
        const { id: checkoutId } = (await toolOutput(checkoutCreation)) as { id?: string };
        expect(checkoutId, await checkoutCreation.text()).toEqual(expect.any(String));
        const storedCheckout = await agent.rest.send('GET', `${CHECKOUT_SESSIONS_PATH}/${checkoutId}`);
        expect(storedCheckout.status(), await storedCheckout.text()).toBe(200);
        const { line_items: storedLineItems } = (await storedCheckout.json()) as { line_items: { item: { id: string } }[] };
        expect(storedLineItems.map(lineItem => lineItem.item.id)).toEqual([product.id]);
    });

    test('cancel_checkout with the idempotency key in meta cancels the checkout', async ({ TestDataService, UcpAgent }) => {
        const mcpChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(mcpChannel.salesChannel.id, { enabledTransports: ['rest', 'mcp'] });
        const product = await TestDataService.createBasicProduct({ visibilities: [{ salesChannelId: mcpChannel.salesChannel.id, visibility: 30 }] });
        const agent = UcpAgent.at(mcpChannel.url);
        const checkoutSession = await agent.rest.send('POST', CHECKOUT_SESSIONS_PATH, { body: { line_items: [{ item: { id: product.id }, quantity: 1 }] } });
        expect(checkoutSession.ok(), await checkoutSession.text()).toBeTruthy();
        const { id: checkoutId } = (await checkoutSession.json()) as { id: string };
        const mcpConnection = await openMcpSession(agent, MCP_STRUCTURED_CONTENT_REVISION);

        const checkoutCancellation = await mcpConnection.call('tools/call', {
            name: 'cancel_checkout',
            arguments: {
                meta: { 'ucp-agent': { profile: agent.identity.profileUrl }, 'idempotency-key': crypto.randomUUID() },
                id: checkoutId,
            },
        }, { ucpAgentHeader: false, idempotencyKey: false });

        expect(checkoutCancellation.status(), await checkoutCancellation.text()).toBe(200);
        const { status } = (await toolOutput(checkoutCancellation)) as { status?: string };
        expect(status, await checkoutCancellation.text()).toBe('canceled');
    });
});

test.describe('MCP transport without Store API MCP @UcpProtocol', () => {
    test('the profile does not advertise MCP although it is enabled', async ({ InstanceMeta, TestDataService, browser }) => {
        test.skip(!satisfies(InstanceMeta.version, STORE_API_MCP_MISSING), 'Store API MCP exists from 6.7.12.0');
        const mcpEnabledChannel = await TestDataService.createStorefrontSalesChannelOnOwnHost();
        await TestDataService.activateUcp(mcpEnabledChannel.salesChannel.id, { enabledTransports: ['rest', 'mcp'] });

        const { ucp } = await fetchDiscoveryDocument(browser, mcpEnabledChannel.url);

        expect(advertisedTransports(ucp)).toEqual(['rest']);
    });
});
