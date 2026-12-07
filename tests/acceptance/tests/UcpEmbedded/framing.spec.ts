import { expect, test } from '@fixtures/AcceptanceTest';
import { openInEmbeddingHost } from '@services/embeddedHost';
import { createEmbeddedSession, FRAMING_ONLY_HOST_ORIGIN, TRUSTED_HOST_ORIGIN } from '@services/embeddedSession';

const FOREIGN_HOST_ORIGIN = 'http://foreign-host.example';

test.describe('Embedded checkout framing @UcpEmbedded', () => {
    test('a trusted host frames the embedded checkout and a foreign host cannot', async ({ TestDataService, UcpAgent, browser }) => {
        const { url: checkoutUrl } = await createEmbeddedSession(TestDataService, UcpAgent, 'checkout');

        const trustedHost = await openInEmbeddingHost(browser, TRUSTED_HOST_ORIGIN, checkoutUrl);
        await expect(trustedHost.page.frameLocator('iframe').getByRole('heading', { name: 'Checkout session' })).toBeVisible();
        expect(trustedHost.frameAncestorRefusals).toEqual([]);

        const foreignHost = await openInEmbeddingHost(browser, FOREIGN_HOST_ORIGIN, checkoutUrl);
        await expect.poll(() => foreignHost.frameAncestorRefusals.length, 'the browser refuses to frame the page').toBeGreaterThan(0);
    });

    test('the embedded checkout links to the configured continue URL', async ({ TestDataService, UcpAgent, page }) => {
        const { url: checkoutUrl, id: checkoutId } = await createEmbeddedSession(TestDataService, UcpAgent, 'checkout', { continueUrlTemplate: 'https://shop.example/continue/{checkoutId}' });

        await page.goto(checkoutUrl);

        await expect(page.getByRole('link', { name: 'Continue checkout' })).toHaveAttribute('href', `https://shop.example/continue/${checkoutId}`);
    });

    test('the embedded cart shows the cart with its product', async ({ TestDataService, UcpAgent, page }) => {
        const { url: cartUrl, productName } = await createEmbeddedSession(TestDataService, UcpAgent, 'cart');

        await page.goto(cartUrl);

        const embeddedCart = page.getByRole('region', { name: 'UCP embedded cart' });
        await expect(embeddedCart.getByRole('heading', { name: 'Cart' })).toBeVisible();
        await expect(embeddedCart.getByRole('cell', { name: productName })).toBeVisible();
    });

    for (const surface of ['cart', 'checkout'] as const) {
        test(`a load of the embedded ${surface} without Origin is served with the host in frame-ancestors and kept private, a foreign Origin is refused`, async ({ TestDataService, UcpAgent, request }) => {
            const { url: embeddedUrl } = await createEmbeddedSession(TestDataService, UcpAgent, surface);

            const loadWithoutOrigin = await request.get(embeddedUrl);
            expect(loadWithoutOrigin.status(), await loadWithoutOrigin.text()).toBe(200);
            expect(loadWithoutOrigin.headers()).toEqual(expect.objectContaining({
                'content-security-policy': `frame-ancestors ${TRUSTED_HOST_ORIGIN} ${FRAMING_ONLY_HOST_ORIGIN}`,
                'cache-control': 'no-store, private',
                'referrer-policy': 'no-referrer',
                'x-robots-tag': 'noindex, nofollow',
            }));
            expect(loadWithoutOrigin.headers()['x-frame-options']).toBeUndefined();

            const foreignOriginLoad = await request.get(embeddedUrl, { headers: { Origin: FOREIGN_HOST_ORIGIN } });
            expect(foreignOriginLoad.status(), await foreignOriginLoad.text()).toBe(403);
        });

        test(`a preflight to the embedded ${surface} from the trusted host is granted, a preflight from a foreign host is refused`, async ({ TestDataService, UcpAgent, request }) => {
            const { url: embeddedUrl } = await createEmbeddedSession(TestDataService, UcpAgent, surface);

            const trustedPreflight = await request.fetch(embeddedUrl, { method: 'OPTIONS', headers: { Origin: TRUSTED_HOST_ORIGIN, 'Access-Control-Request-Method': 'GET' } });
            expect(trustedPreflight.status(), await trustedPreflight.text()).toBe(204);
            expect(trustedPreflight.headers()['access-control-allow-origin']).toBe(TRUSTED_HOST_ORIGIN);
            expect(trustedPreflight.headers()['access-control-allow-methods']).toContain('GET');
            expect(trustedPreflight.headers()['access-control-allow-headers']).toContain('Content-Type');
            expect(trustedPreflight.headers()['content-security-policy']).toBe(`frame-ancestors ${TRUSTED_HOST_ORIGIN} ${FRAMING_ONLY_HOST_ORIGIN}`);

            const foreignPreflight = await request.fetch(embeddedUrl, { method: 'OPTIONS', headers: { Origin: FOREIGN_HOST_ORIGIN, 'Access-Control-Request-Method': 'GET' } });
            expect(foreignPreflight.status(), await foreignPreflight.text()).toBe(403);
        });
    }
});
