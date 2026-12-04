import { expect, test } from '@fixtures/AcceptanceTest';
import { protocolErrorCode } from '@services/ucpMessages';

test.describe('Payment tokenization @UcpProtocol', () => {
    test('a channel without a tokenizing payment handler does not serve tokenize', async ({ TestDataService, UcpAgent }) => {
        const channelWithoutTokenizingHandler = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(channelWithoutTokenizingHandler.salesChannel.id);

        // The tokenize endpoint is the API of a tokenizing payment handler (payment/tokenization.md), and the
        // specification names no status for a business that runs none. The SDK serves the endpoint only when a
        // tokenizing handler is registered, and answers an endpoint it does not serve with 404 endpoint_not_found.
        const tokenizeRefusal = await UcpAgent.at(channelWithoutTokenizingHandler.url).rest.send('POST', '/ucp/v1/tokenize', {
            body: {
                type: 'tokenized',
                handler_id: 'test',
                credential: { type: 'test' },
                binding: { type: 'dev.ucp.shopping.checkout', id: crypto.randomUUID() },
            },
        });

        expect(tokenizeRefusal.status(), await tokenizeRefusal.text()).toBe(404);
        expect(await protocolErrorCode(tokenizeRefusal)).toBe('endpoint_not_found');
    });
});
