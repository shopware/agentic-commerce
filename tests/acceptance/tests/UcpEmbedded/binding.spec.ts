import { expect, test } from '@fixtures/AcceptanceTest';
import type { FixtureTypes } from '@fixtures/AcceptanceTest';
import { CARTS_PATH, CHECKOUT_SESSIONS_PATH } from '@services/shoppingRoutes';

const TRUSTED_HOST_ORIGIN = 'http://trusted-host.example';
const CONTINUE_URL_TEMPLATE = 'https://shop.example/continue/{checkoutId}';

type EmbeddedSurface = 'cart' | 'checkout';

const CREATION_PATH_BY_SURFACE: Record<EmbeddedSurface, string> = { cart: CARTS_PATH, checkout: CHECKOUT_SESSIONS_PATH };

interface SessionResponse {
    id: string
    continue_url?: string
    ucp: { version: string, services?: Record<string, unknown[]> }
}

async function createSession(
    TestDataService: FixtureTypes['TestDataService'],
    UcpAgent: FixtureTypes['UcpAgent'],
    surface: EmbeddedSurface,
    configOverrides: Parameters<FixtureTypes['TestDataService']['activateUcp']>[1],
): Promise<{ session: SessionResponse, channelUrl: string }> {
    const channel = await TestDataService.createStorefrontSalesChannel();
    await TestDataService.activateUcp(channel.salesChannel.id, configOverrides);
    const product = await TestDataService.createBasicProduct({ visibilities: [{ salesChannelId: channel.salesChannel.id, visibility: 30 }] });
    const creation = await UcpAgent.at(channel.url).rest.send('POST', CREATION_PATH_BY_SURFACE[surface], { body: { line_items: [{ item: { id: product.id }, quantity: 1 }] } });
    expect(creation.ok(), await creation.text()).toBeTruthy();

    return { session: (await creation.json()) as SessionResponse, channelUrl: channel.url };
}

// The binding's query parameters: `ec_*` for a checkout, `ep_*` for a cart (shopping/checkout/embedded.md and
// shopping/cart/embedded.md, "Loading an Embedded ... URL").
const HOST_PARAMETERS = { cart: { auth: 'ep_auth', version: 'ep_version' }, checkout: { auth: 'ec_auth', version: 'ec_version' } } as const;

test.describe('Embedded service binding @UcpEmbedded', () => {
    for (const surface of ['cart', 'checkout'] as const) {
        // shopping/checkout/embedded.md "Per-Checkout Configuration" and shopping/cart/embedded.md
        // "Per-Cart Configuration": the business MUST include an embedded service binding with
        // config.delegate, and the host loads continue_url in an embedded context.
        test(`a ${surface} on a channel that serves the embedded page carries the embedded binding and continues on a page it may load`, async ({ TestDataService, UcpAgent, request }) => {
            const { session, channelUrl } = await createSession(TestDataService, UcpAgent, surface, {
                enabledTransports: ['rest', 'embedded'],
                embeddedAllowedOrigins: [TRUSTED_HOST_ORIGIN],
                embeddedFrameAncestors: [TRUSTED_HOST_ORIGIN],
                continueUrlTemplate: CONTINUE_URL_TEMPLATE,
            });

            expect(session.ucp.services, JSON.stringify(session.ucp, null, 2)).toEqual({
                'dev.ucp.shopping': [{ version: session.ucp.version, transport: 'embedded', config: { delegate: [], color_scheme: ['light', 'dark'] } }],
            });
            const continueUrl = session.continue_url ?? '';
            expect(continueUrl).toContain(`${channelUrl}ucp/embedded/${surface}/${session.id}?${HOST_PARAMETERS[surface].auth}=`);

            const sessionUrl = new URL(continueUrl);
            sessionUrl.searchParams.set(HOST_PARAMETERS[surface].version, session.ucp.version);
            const page = await request.get(sessionUrl.toString(), { headers: { Origin: TRUSTED_HOST_ORIGIN } });

            expect(page.status(), await page.text()).toBe(200);
            expect(await page.text()).toContain(session.id);
        });

        test(`a ${surface} on a channel without the embedded transport is redirect-only`, async ({ TestDataService, UcpAgent }) => {
            const { session } = await createSession(TestDataService, UcpAgent, surface, {
                enabledTransports: ['rest'],
                continueUrlTemplate: CONTINUE_URL_TEMPLATE,
            });

            expect(session.ucp.services, JSON.stringify(session.ucp, null, 2)).toBeUndefined();
            expect(session.continue_url).toBe(surface === 'checkout' ? `https://shop.example/continue/${session.id}` : undefined);
        });
    }
});
