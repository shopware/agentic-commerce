import { expect } from '@playwright/test';
import type { FixtureTypes } from '@fixtures/AcceptanceTest';
import { CARTS_PATH, CHECKOUT_SESSIONS_PATH } from './shoppingRoutes';

export const TRUSTED_HOST_ORIGIN = 'http://trusted-host.example';
export const FRAMING_ONLY_HOST_ORIGIN = 'http://framing-only-host.example';

export type EmbeddedSurface = 'cart' | 'checkout';

const CREATION_PATH_BY_SURFACE: Record<EmbeddedSurface, string> = { cart: CARTS_PATH, checkout: CHECKOUT_SESSIONS_PATH };

export interface EmbeddedSession {
    /** The embedded page, already authenticated, without the host's `ec_*` or `ep_*` parameters. */
    url: string
    id: string
    productName: string
    /** `ucp.version` of the response that created the cart or checkout. */
    version: string
}

/**
 * Creates a cart or checkout on a new channel that serves the embedded transport to
 * `TRUSTED_HOST_ORIGIN` (and lets `FRAMING_ONLY_HOST_ORIGIN` frame it), and returns the URL a host
 * loads. The URL comes from the admin `embedded-auth` route today; once responses hand out
 * `continue_url` with `ec_auth`, only this helper changes.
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
    const { id, ucp } = (await embeddedSessionResponse.json()) as { id: string, ucp: { version: string } };

    const url = await TestDataService.embeddedPageUrl(embeddingChannel.salesChannel.id, embeddingChannel.url, surface, id);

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
