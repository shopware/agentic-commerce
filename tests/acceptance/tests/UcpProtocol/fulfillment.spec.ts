import { expect, test } from '@fixtures/AcceptanceTest';
import { createCompletableCheckout } from '@services/completableCheckout';

interface FulfillmentMethod {
    id: string
    type: string
    line_item_ids: string[]
    selected_destination_id?: string | null
    destinations?: { id: string, type: string }[]
    groups?: { id: string, selected_option_id?: string | null, options: { id: string, title: string, totals: { type: string, amount: number }[] }[] }[]
}

interface CheckoutWithFulfillment {
    ucp: { capabilities: Record<string, unknown> }
    line_items: { id: string, quantity: number }[]
    fulfillment: { methods: FulfillmentMethod[] }
    messages?: { type: string, code: string, path?: string, severity?: string }[]
}

// shopping/extensions/fulfillment.md, pinned schemas/shopping/types/fulfillment*.json
test.describe('Fulfillment extension @UcpProtocol', () => {
    test('a checkout with a shipping address reports how and where it ships', async ({ TestDataService, UcpAgent }) => {
        const { agent, checkoutPath } = await createCompletableCheckout(TestDataService, UcpAgent);

        const storedCheckout = await agent.rest.send('GET', checkoutPath);
        expect(storedCheckout.status(), await storedCheckout.text()).toBe(200);
        const checkout = (await storedCheckout.json()) as CheckoutWithFulfillment;

        expect(Object.keys(checkout.ucp.capabilities)).toContain('dev.ucp.shopping.fulfillment');
        const [method] = checkout.fulfillment.methods;
        expect(method.type).toBe('shipping');
        expect(method.line_item_ids).toEqual(checkout.line_items.map(lineItem => lineItem.id));
        // "Destinations": every destination in a response carries `type` and `id`.
        expect(method.destinations).toHaveLength(1);
        expect(method.destinations?.[0]).toMatchObject({ type: 'shipping_address', street_address: '1 Test Street', postal_code: 'SW1A 1AA', address_country: 'GB' });
        expect(method.selected_destination_id).toBe(method.destinations?.[0].id);
        // "Business Response Behavior": a platform without `supports_multi_group` gets one group per method.
        expect(method.groups).toHaveLength(1);
        const [group] = method.groups ?? [];
        expect(group.options.length).toBeGreaterThan(0);
        for (const option of group.options) {
            expect(option.title).not.toBe('');
            expect(option.totals.length).toBeGreaterThan(0);
        }
        expect(group.options.map(option => option.id)).toContain(group.selected_option_id);
    });

    test('selecting the destination the checkout reports keeps it', async ({ TestDataService, UcpAgent }) => {
        const { agent, buyer, lineItems, checkoutPath } = await createCompletableCheckout(TestDataService, UcpAgent);
        const reported = (await (await agent.rest.send('GET', checkoutPath)).json()) as CheckoutWithFulfillment;
        const destinationId = reported.fulfillment.methods[0].selected_destination_id;

        const selected = await agent.rest.send('PUT', checkoutPath, {
            body: { line_items: lineItems, buyer, fulfillment: { methods: [{ id: 'shipping', line_item_ids: reported.line_items.map(lineItem => lineItem.id), selected_destination_id: destinationId }] } },
        });
        expect(selected.status(), await selected.text()).toBe(200);
        const [method] = ((await selected.json()) as CheckoutWithFulfillment).fulfillment.methods;

        // "Selection and Location Identity": the same id, and exactly one destination with it.
        expect(method.selected_destination_id).toBe(destinationId);
        expect(method.destinations?.filter(destination => destination.id === destinationId)).toHaveLength(1);
    });

    test('a destination the checkout does not know is rejected and leaves the checkout unchanged', async ({ TestDataService, UcpAgent }) => {
        const { agent, buyer, lineItems, checkoutPath } = await createCompletableCheckout(TestDataService, UcpAgent);
        const reported = (await (await agent.rest.send('GET', checkoutPath)).json()) as CheckoutWithFulfillment;

        const rejected = await agent.rest.send('PUT', checkoutPath, {
            body: {
                line_items: lineItems.map(lineItem => ({ ...lineItem, quantity: 2 })),
                buyer,
                fulfillment: { methods: [{ id: 'shipping', line_item_ids: reported.line_items.map(lineItem => lineItem.id), selected_destination_id: 'no-such-destination' }] },
            },
        });
        expect(rejected.status(), await rejected.text()).toBe(200);
        const rejectedCheckout = (await rejected.json()) as CheckoutWithFulfillment;

        // "Selection and Location Identity": the Business MUST leave the Checkout unchanged and MUST return
        // a recoverable error whose path selects the attempted selected_destination_id.
        expect(rejectedCheckout.messages).toContainEqual(expect.objectContaining({ type: 'error', severity: 'recoverable', path: '$.fulfillment.methods[0].selected_destination_id' }));
        expect(rejectedCheckout.line_items.map(lineItem => lineItem.quantity)).toEqual([1]);
        expect(rejectedCheckout.fulfillment.methods[0].selected_destination_id).toBe(reported.fulfillment.methods[0].selected_destination_id);

        const storedCheckout = (await (await agent.rest.send('GET', checkoutPath)).json()) as CheckoutWithFulfillment;
        expect(storedCheckout.line_items.map(lineItem => lineItem.quantity)).toEqual([1]);
    });
});
