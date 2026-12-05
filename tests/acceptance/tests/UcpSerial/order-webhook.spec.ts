import { expect, test } from '@fixtures/AcceptanceTest';
import type { FixtureTypes } from '@fixtures/AcceptanceTest';
import type { APIRequestContext } from '@playwright/test';
import { createCompletableCheckout, placeOrder } from '@services/completableCheckout';
import { changeOrderState, checkWebhookSignature, clearCapturedWebhook, placeOrderSendingWebhooksToCapture, waitForCapturedWebhook } from '@services/webhookCapture';
import type { CapturedWebhook, WebhookCapture } from '@services/webhookCapture';

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

async function expectSignedOrderWebhook(
    { TestDataService, UcpSigner, request }: Pick<FixtureTypes, 'TestDataService' | 'UcpSigner'> & { request: APIRequestContext },
    capture: WebhookCapture,
    salesChannelId: string,
    orderId: string,
): Promise<CapturedWebhook> {
    const webhook = await waitForCapturedWebhook(TestDataService, request, capture);
    expect(webhook.body, 'the captured webhook is about this order').toContain(orderId);
    expect(webhook.headers['webhook-id']).toBeTruthy();
    expect(webhook.headers['webhook-timestamp']).toMatch(/^\d+$/);

    const signatureCheck = await checkWebhookSignature(webhook, capture, await TestDataService.getProfileSigningKeys(salesChannelId), UcpSigner);
    expect(signatureCheck.digestMatchesBody, webhook.headers['content-digest']).toBe(true);
    expect(signatureCheck.coveredComponents).toContain('content-digest');
    expect(signatureCheck.verified, `${webhook.headers['signature-input']} with key ${signatureCheck.keyId}`).toBe(true);

    return webhook;
}

test.describe('Order webhook @UcpSerial', () => {
    test('a completed checkout and a later order state change each send a signed webhook', async ({ TestDataService, UcpAgent, UcpSigner, request }) => {
        const { capture, salesChannelId, placedOrder } = await placeOrderSendingWebhooksToCapture(TestDataService, UcpAgent, request);

        await test.step('completion sends the new order', async () => {
            const creationWebhook = await expectSignedOrderWebhook({ TestDataService, UcpSigner, request }, capture, salesChannelId, placedOrder.id);
            expect(creationWebhook.headers['ucp-agent']).toMatch(/^profile="[^"]+\/\.well-known\/ucp"$/);
        });

        await test.step('a state change sends the order again', async () => {
            await clearCapturedWebhook(request, capture);
            await changeOrderState(TestDataService, placedOrder.id, 'process');

            await expectSignedOrderWebhook({ TestDataService, UcpSigner, request }, capture, salesChannelId, placedOrder.id);
        });
    });

    // shopping/order/index.md, "Webhook Signature Verification": signed by REST request signing (signatures.md).
    test('the signature covers the components of REST request signing and carries no alg', async ({ TestDataService, UcpAgent, UcpSigner, request }) => {
        const { capture, salesChannelId } = await placeOrderSendingWebhooksToCapture(TestDataService, UcpAgent, request);
        const creationWebhook = await waitForCapturedWebhook(TestDataService, request, capture);

        const signatureCheck = await checkWebhookSignature(creationWebhook, capture, await TestDataService.getProfileSigningKeys(salesChannelId), UcpSigner);

        expect(signatureCheck.coveredComponents).toEqual(expect.arrayContaining(['@method', '@authority', '@path', 'ucp-agent', 'content-digest', 'content-type']));
        expect(creationWebhook.headers['signature-input']).not.toContain(';alg=');
        expect(signatureCheck.verified).toBe(true);
    });

    // shopping/order/index.md, "Order Event Webhook": Webhook-Id is the unique event identifier.
    test('each order state change sends a webhook with its own UUID', async ({ TestDataService, UcpAgent, request }) => {
        const { capture, placedOrder } = await placeOrderSendingWebhooksToCapture(TestDataService, UcpAgent, request);

        const webhookIds: string[] = [];
        for (const transition of ['process', 'complete']) {
            await clearCapturedWebhook(request, capture);
            await changeOrderState(TestDataService, placedOrder.id, transition);
            const stateChangeWebhook = await waitForCapturedWebhook(TestDataService, request, capture, `the shop sent no webhook for ${transition}`);
            webhookIds.push(stateChangeWebhook.headers['webhook-id']);
        }

        expect(new Set(webhookIds).size, webhookIds.join(', ')).toBe(2);
        for (const webhookId of webhookIds) {
            expect(webhookId).toMatch(UUID);
        }
    });

    test('a state change webhook names the shop\'s profile and links the order on the channel\'s domain', async ({ TestDataService, UcpAgent, request }) => {
        const { capture, channelUrl, placedOrder } = await placeOrderSendingWebhooksToCapture(TestDataService, UcpAgent, request);
        await clearCapturedWebhook(request, capture);
        await changeOrderState(TestDataService, placedOrder.id, 'process');

        const stateChangeWebhook = await waitForCapturedWebhook(TestDataService, request, capture);
        // shopping/order/index.md, "Events": the payload is the order itself.
        const order = JSON.parse(stateChangeWebhook.body) as { permalink_url: string };

        expect(stateChangeWebhook.headers['ucp-agent']).toMatch(/^profile="[^"]+\/\.well-known\/ucp"$/);
        expect(new URL(order.permalink_url).host, order.permalink_url).toBe(new URL(channelUrl).host);
    });

    // shopping/order/index.md, "Webhook URL Configuration": the business discovers the URL from the platform's profile.
    test('completion sends the order to the webhook_url the agent publishes', async ({ TestDataService, UcpAgentWithProfile, request }) => {
        const capture = await TestDataService.createWebhookCaptureChannel();
        const agentPublishingWebhookUrl = await UcpAgentWithProfile({ orderWebhookUrl: capture.targetUrl });
        const { agent, salesChannelId, checkoutPath } = await createCompletableCheckout(TestDataService, agentPublishingWebhookUrl);
        await clearCapturedWebhook(request, capture);

        const placedOrder = await placeOrder(TestDataService, agent, salesChannelId, checkoutPath);

        const creationWebhook = await waitForCapturedWebhook(TestDataService, request, capture, 'no webhook reached the URL the agent published');
        expect(creationWebhook.body).toContain(placedOrder.id);
    });

    test('the webhook body is the order', async ({ TestDataService, UcpAgent, request }) => {
        const { capture, placedOrder } = await placeOrderSendingWebhooksToCapture(TestDataService, UcpAgent, request);

        const creationWebhook = await waitForCapturedWebhook(TestDataService, request, capture);

        expect(JSON.parse(creationWebhook.body)).toMatchObject({ id: placedOrder.id });
    });
});
