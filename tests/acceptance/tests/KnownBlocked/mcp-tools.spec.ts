import { satisfies } from 'compare-versions';
import { expect, test } from '@fixtures/AcceptanceTest';
import { openMcpSession, STORE_API_MCP_MISSING } from '@services/mcpSession';

const UCP_SHOPPING_TOOLS = [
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

test.describe('MCP tools @UcpKnownBlocked @UcpBlockedByD5', () => {
    test('tools/list offers every UCP shopping tool', async ({ InstanceMeta, TestDataService, UcpAgent }) => {
        test.skip(satisfies(InstanceMeta.version, STORE_API_MCP_MISSING), 'Store API MCP arrived in 6.7.12.0');
        const mcpChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(mcpChannel.salesChannel.id, { enabledTransports: ['rest', 'mcp'] });
        const mcpConnection = await openMcpSession(UcpAgent.at(mcpChannel.url));

        const offeredToolsResponse = await mcpConnection.call('tools/list');

        expect(offeredToolsResponse.status(), await offeredToolsResponse.text()).toBe(200);
        const { result: { tools } } = (await offeredToolsResponse.json()) as { result: { tools: { name: string }[] } };
        expect(tools.map(tool => tool.name)).toEqual(expect.arrayContaining(UCP_SHOPPING_TOOLS));
    });
});
