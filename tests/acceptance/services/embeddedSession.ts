import { expect } from '@playwright/test';
import type { FixtureTypes } from '@fixtures/AcceptanceTest';
import { CARTS_PATH, CHECKOUT_SESSIONS_PATH } from './shoppingRoutes';

export const TRUSTED_HOST_ORIGIN = 'http://trusted-host.example';
export const FRAMING_ONLY_HOST_ORIGIN = 'http://framing-only-host.example';

export type EmbeddedSurface = 'cart' | 'checkout';

const CREATION_PATH_BY_SURFACE: Record<EmbeddedSurface, string> = { cart: CARTS_PATH, checkout: CHECKOUT_SESSIONS_PATH };

// The auth parameter the business puts into `continue_url`: `ec_auth` for a checkout, `ep_auth` for a cart
// (shopping/checkout/embedded.md and shopping/cart/embedded.md, "Loading an Embedded ... URL").
const AUTH_PARAMETER_BY_SURFACE: Record<EmbeddedSurface, string> = { cart: 'ep_auth', checkout: 'ec_auth' };

export interface EmbeddedSession {
    /** The session's `continue_url`: the embedded page with its auth token, without the host's version or other parameters. */
    url: string
    id: string
    productName: string
    /** `ucp.version` of the response that created the cart or checkout. */
    version: string
}

/**
 * Creates a cart or checkout on a new channel that serves the embedded transport to
 * `TRUSTED_HOST_ORIGIN` (and lets `FRAMING_ONLY_HOST_ORIGIN` frame it), and returns the URL a host
 * loads: the `continue_url` of the creation response, which a channel serving the embedded page
 * points at that page with its auth token.
 */
export async function createEmbeddedSession(
    TestDataService: FixtureTypes['TestDataService'],
    UcpAgent: FixtureTypes['UcpAgent'],
    surface: EmbeddedSurface,
    configOverrides: { continueUrlTemplate?: string } = {},
): Promise<EmbeddedSession> {
    const embeddingChannel = await TestDataService.createStorefrontSalesChannel();
    await TestDataService.activateUcp(embeddingChannel.salesChannel.id, {
        enabledTransports: ['rest', 'embedded'],
        embeddedAllowedOrigins: [TRUSTED_HOST_ORIGIN],
        embeddedFrameAncestors: [TRUSTED_HOST_ORIGIN, FRAMING_ONLY_HOST_ORIGIN],
        ...configOverrides,
    });
    const product = await TestDataService.createBasicProduct({ visibilities: [{ salesChannelId: embeddingChannel.salesChannel.id, visibility: 30 }] });
    const embeddedSessionResponse = await UcpAgent.at(embeddingChannel.url).rest.send('POST', CREATION_PATH_BY_SURFACE[surface], { body: { line_items: [{ item: { id: product.id }, quantity: 1 }] } });
    expect(embeddedSessionResponse.ok(), await embeddedSessionResponse.text()).toBeTruthy();
    const { id, ucp, continue_url: url = '' } = (await embeddedSessionResponse.json()) as { id: string, ucp: { version: string }, continue_url?: string };
    expect(url, 'the session continues on its embedded page').toContain(`${embeddingChannel.url}ucp/embedded/${surface}/${id}?${AUTH_PARAMETER_BY_SURFACE[surface]}=`);

    return { url, id, productName: product.name, version: ucp.version };
}

/** The embedded URL as a host loads it: augmented with the binding's query parameters (`ec_version`, `ep_version`, ...). */
export function withHostParameters(url: string, parameters: Record<string, string>): string {
    const augmented = new URL(url);
    for (const [name, value] of Object.entries(parameters)) {
        augmented.searchParams.set(name, value);
    }

    return augmented.toString();
}
