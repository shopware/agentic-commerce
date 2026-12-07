import { expect, test } from '@fixtures/AcceptanceTest';
import { CARTS_PATH, CHECKOUT_SESSIONS_PATH } from '@services/shoppingRoutes';

const ALLOWED_HOST_ORIGIN = 'http://allowed-host.example';
const FOREIGN_HOST_ORIGIN = 'http://foreign-host.example';
const EMBEDDED_VERSION = '2026-08-25';
// The binding names the auth parameter: `ec_auth` for a checkout (shopping/checkout/embedded.md), `ep_auth`
// for a cart (shopping/cart/embedded.md, "Loading an Embedded Cart URL").
const AUTH_PARAMETER = { cart: 'ep_auth', checkout: 'ec_auth' } as const;

/** A cart or checkout of a channel that serves the embedded page: its `continue_url` is that page with its auth token. */
interface EmbeddableSession {
    id: string
    continue_url?: string
}

test.describe('Embedded allowed origin reading the page @UcpEmbedded', () => {
    for (const [surface, creationPath] of [['cart', CARTS_PATH], ['checkout', CHECKOUT_SESSIONS_PATH]] as const) {
        for (const platformPolicy of ['listed', 'all'] as const) {
            test(`a GET to the embedded ${surface} is served to an allowed origin and refused to a foreign one, with ${platformPolicy} platforms`, async ({ TestDataService, UcpAgent, request }) => {
                const embeddingChannel = await TestDataService.createStorefrontSalesChannel();
                await TestDataService.activateUcp(embeddingChannel.salesChannel.id, {
                    enabledTransports: ['rest', 'embedded'],
                    embeddedAllowedOrigins: [ALLOWED_HOST_ORIGIN],
                    embeddedFrameAncestors: [ALLOWED_HOST_ORIGIN],
                    ...(platformPolicy === 'all' ? { platformPolicy, agentAllowlist: [] } : {}),
                });
                const product = await TestDataService.createBasicProduct({ visibilities: [{ salesChannelId: embeddingChannel.salesChannel.id, visibility: 30 }] });
                const createdEmbeddedSession = await UcpAgent.at(embeddingChannel.url).rest.send('POST', creationPath, { body: { line_items: [{ item: { id: product.id }, quantity: 1 }] } });
                expect(createdEmbeddedSession.ok(), await createdEmbeddedSession.text()).toBeTruthy();
                const { id, continue_url: embeddedUrl = '' } = (await createdEmbeddedSession.json()) as EmbeddableSession;
                expect(embeddedUrl, 'the session continues on its embedded page').toContain(`${embeddingChannel.url}ucp/embedded/${surface}/${id}?${AUTH_PARAMETER[surface]}=`);

                const allowedOriginResponse = await request.get(embeddedUrl, { headers: { Origin: ALLOWED_HOST_ORIGIN } });

                expect(allowedOriginResponse.status(), await allowedOriginResponse.text()).toBe(200);
                expect(allowedOriginResponse.headers()['access-control-allow-origin']).toBe(ALLOWED_HOST_ORIGIN);
                expect(allowedOriginResponse.headers()['content-security-policy']).toBe(`frame-ancestors ${ALLOWED_HOST_ORIGIN}`);

                const foreignOriginResponse = await request.get(embeddedUrl, { headers: { Origin: FOREIGN_HOST_ORIGIN } });

                expect(foreignOriginResponse.status()).toBe(403);
                expect(foreignOriginResponse.headers()['access-control-allow-origin']).not.toBe(FOREIGN_HOST_ORIGIN);
            });
        }

        test(`a GET to the versioned embedded ${surface} route gets the same origin and framing headers as the unversioned one`, async ({ TestDataService, UcpAgent, request }) => {
            const embeddingChannel = await TestDataService.createStorefrontSalesChannel();
            await TestDataService.activateUcp(embeddingChannel.salesChannel.id, {
                enabledTransports: ['rest', 'embedded'],
                embeddedAllowedOrigins: [ALLOWED_HOST_ORIGIN],
                embeddedFrameAncestors: [ALLOWED_HOST_ORIGIN],
            });
            const product = await TestDataService.createBasicProduct({ visibilities: [{ salesChannelId: embeddingChannel.salesChannel.id, visibility: 30 }] });
            const createdEmbeddedSession = await UcpAgent.at(embeddingChannel.url).rest.send('POST', creationPath, { body: { line_items: [{ item: { id: product.id }, quantity: 1 }] } });
            expect(createdEmbeddedSession.ok(), await createdEmbeddedSession.text()).toBeTruthy();
            const { id, continue_url: unversionedUrl = '' } = (await createdEmbeddedSession.json()) as EmbeddableSession;
            expect(unversionedUrl, 'the session continues on its embedded page').toContain(`${embeddingChannel.url}ucp/embedded/${surface}/${id}?${AUTH_PARAMETER[surface]}=`);
            const versionedUrl = unversionedUrl.replace('/ucp/embedded/', `/ucp/${EMBEDDED_VERSION}/embedded/`);
            expect(versionedUrl).not.toBe(unversionedUrl);

            const allowedOriginResponse = await request.get(versionedUrl, { headers: { Origin: ALLOWED_HOST_ORIGIN } });

            expect(allowedOriginResponse.status(), await allowedOriginResponse.text()).toBe(200);
            expect(allowedOriginResponse.headers()['access-control-allow-origin']).toBe(ALLOWED_HOST_ORIGIN);
            expect(allowedOriginResponse.headers()['content-security-policy']).toBe(`frame-ancestors ${ALLOWED_HOST_ORIGIN}`);
            expect(allowedOriginResponse.headers()['x-frame-options']).toBeUndefined();
            expect(allowedOriginResponse.headers()['referrer-policy']).toBe('no-referrer');

            const foreignOriginResponse = await request.get(versionedUrl, { headers: { Origin: FOREIGN_HOST_ORIGIN } });

            expect(foreignOriginResponse.status()).toBe(403);
            expect(foreignOriginResponse.headers()['access-control-allow-origin']).not.toBe(FOREIGN_HOST_ORIGIN);

            const preflightResponse = await request.fetch(versionedUrl, { method: 'OPTIONS', headers: { Origin: ALLOWED_HOST_ORIGIN, 'Access-Control-Request-Method': 'GET' } });

            expect(preflightResponse.status()).toBe(204);
            expect(preflightResponse.headers()['access-control-allow-origin']).toBe(ALLOWED_HOST_ORIGIN);
        });

        test(`the embedded ${surface} is refused without a token, with another resource's token and with a forged one`, async ({ TestDataService, UcpAgent, request }) => {
            const embeddingChannel = await TestDataService.createStorefrontSalesChannel();
            await TestDataService.activateUcp(embeddingChannel.salesChannel.id, {
                enabledTransports: ['rest', 'embedded'],
                embeddedAllowedOrigins: [ALLOWED_HOST_ORIGIN],
                embeddedFrameAncestors: [ALLOWED_HOST_ORIGIN],
            });
            const product = await TestDataService.createBasicProduct({ visibilities: [{ salesChannelId: embeddingChannel.salesChannel.id, visibility: 30 }] });
            const createSession = async () => {
                const created = await UcpAgent.at(embeddingChannel.url).rest.send('POST', creationPath, { body: { line_items: [{ item: { id: product.id }, quantity: 1 }] } });
                expect(created.ok(), await created.text()).toBeTruthy();

                return (await created.json()) as EmbeddableSession;
            };
            const { id } = await createSession();
            const otherSession = await createSession();
            const bareUrl = `${embeddingChannel.url}ucp/embedded/${surface}/${id}`;
            const otherToken = new URL(otherSession.continue_url ?? '').searchParams.get(AUTH_PARAMETER[surface]) ?? '';
            expect(otherToken, JSON.stringify(otherSession, null, 2)).not.toBe('');

            for (const url of [bareUrl, `${bareUrl}?${AUTH_PARAMETER[surface]}=${encodeURIComponent(otherToken)}`, `${bareUrl}?${AUTH_PARAMETER[surface]}=v1.forged.token`]) {
                const refused = await request.get(url, { headers: { Origin: ALLOWED_HOST_ORIGIN } });

                expect(refused.status(), url).toBe(403);
                expect(await refused.text()).toContain('access_denied');
                expect(refused.headers()['cache-control']).toContain('no-store');
            }
        });
    }
});
