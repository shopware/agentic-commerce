import { expect, test } from '@fixtures/AcceptanceTest';
import { CARTS_PATH } from '@services/shoppingRoutes';

const unknownCodes = { codes: ['NO-SUCH-CODE'] };

test.describe('Discount codes on a cart @UcpKnownBlocked @UcpBlockedByD20', () => {
    test('an unknown code on a cart update is reported as rejected', async ({ TestDataService, UcpAgent }) => {
        const ucpChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(ucpChannel.salesChannel.id);
        const product = await TestDataService.createBasicProduct({ visibilities: [{ salesChannelId: ucpChannel.salesChannel.id, visibility: 30 }] });
        const lineItems = [{ item: { id: product.id }, quantity: 1 }];
        const agent = UcpAgent.at(ucpChannel.url);

        const cartBeforeDiscount = await agent.rest.send('POST', CARTS_PATH, { body: { line_items: lineItems } });
        expect(cartBeforeDiscount.ok(), await cartBeforeDiscount.text()).toBeTruthy();
        const { id: cartId } = (await cartBeforeDiscount.json()) as { id: string };

        const unknownCodeRefusal = await agent.rest.send('PUT', `${CARTS_PATH}/${cartId}`, { body: { line_items: lineItems, discounts: unknownCodes } });
        const { messages = [] } = (await unknownCodeRefusal.json()) as { messages?: unknown[] };

        expect(unknownCodeRefusal.status(), await unknownCodeRefusal.text()).toBe(200);
        expect(messages).not.toHaveLength(0);
    });
});
