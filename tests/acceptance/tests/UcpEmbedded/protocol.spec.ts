import { expect, test } from '@fixtures/AcceptanceTest';
import { openInEmbeddingHost } from '@services/embeddedHost';
import type { EmbeddingHostPage } from '@services/embeddedHost';
import { createEmbeddedSession, FRAMING_ONLY_HOST_ORIGIN, TRUSTED_HOST_ORIGIN, withHostParameters } from '@services/embeddedSession';
import type { EmbeddedSurface } from '@services/embeddedSession';

// The Embedded Protocol of UCP 2026-08-25: embedded-protocol.md, shopping/checkout/embedded.md,
// shopping/cart/embedded.md and services/shopping/embedded.openrpc.json.

interface EmbeddedMessage {
    jsonrpc: string
    id?: string
    method?: string
    params?: Record<string, unknown>
    result?: unknown
    error?: { code: number, message: string }
}

// The suite compiles without the DOM library, so the browser-side code types what it touches.
interface HostPort {
    onmessage: ((event: { data: EmbeddedMessage }) => void) | null
    postMessage(message: unknown): void
}

interface HostScope {
    MessageChannel: new () => { port1: HostPort, port2: unknown }
    portMessages: EmbeddedMessage[]
}

interface Binding {
    versionParameter: string
    colorSchemeParameter: string
    methodPrefix: string
}

const BINDING_BY_SURFACE: Record<EmbeddedSurface, Binding> = {
    checkout: { versionParameter: 'ec_version', colorSchemeParameter: 'ec_color_scheme', methodPrefix: 'ec' },
    cart: { versionParameter: 'ep_version', colorSchemeParameter: 'ep_color_scheme', methodPrefix: 'ep.cart' },
};

const OTHER_UCP_VERSION = '2026-04-08';

async function receivedMessages(host: EmbeddingHostPage): Promise<EmbeddedMessage[]> {
    return (await host.receivedMessages()) as EmbeddedMessage[];
}

async function readyRequest(host: EmbeddingHostPage, method: string): Promise<EmbeddedMessage> {
    await expect.poll(async () => (await receivedMessages(host)).map(message => message.method), `the ${method} request`).toContain(method);

    return (await receivedMessages(host)).find(message => message.method === method) as EmbeddedMessage;
}

test.describe('Embedded Protocol @UcpEmbedded', () => {
    for (const surface of ['checkout', 'cart'] as const) {
        const { versionParameter, colorSchemeParameter, methodPrefix } = BINDING_BY_SURFACE[surface];

        test(`the embedded ${surface}, loaded with ${versionParameter} by a trusted host, sends the ${methodPrefix}.ready request and nothing before it`, async ({ TestDataService, UcpAgent, browser }) => {
            const session = await createEmbeddedSession(TestDataService, UcpAgent, surface);

            const trustedHost = await openInEmbeddingHost(browser, TRUSTED_HOST_ORIGIN, withHostParameters(session.url, { [versionParameter]: session.version }));

            // `delegate` is required and the page accepts no delegation; `auth` is optional and the page
            // needs none, because the URL carries the business-defined token.
            await expect.poll(() => receivedMessages(trustedHost), `the messages the embedded ${surface} posted to the host`)
                .toEqual([{ jsonrpc: '2.0', id: expect.any(String), method: `${methodPrefix}.ready`, params: { delegate: [] } }]);
        });

        test(`after the host confirms the handshake, the embedded ${surface} sends ${methodPrefix}.start with the full ${surface}`, async ({ TestDataService, UcpAgent, browser }) => {
            const session = await createEmbeddedSession(TestDataService, UcpAgent, surface);
            const trustedHost = await openInEmbeddingHost(browser, TRUSTED_HOST_ORIGIN, withHostParameters(session.url, { [versionParameter]: session.version }));
            const ready = await readyRequest(trustedHost, `${methodPrefix}.ready`);

            await trustedHost.postFromHost({ jsonrpc: '2.0', id: ready.id, result: { ucp: { version: session.version, status: 'success' } } });

            await expect.poll(async () => (await receivedMessages(trustedHost)).filter(message => message.method === `${methodPrefix}.start`), `the ${methodPrefix}.start notification`)
                .toEqual([{
                    jsonrpc: '2.0',
                    method: `${methodPrefix}.start`,
                    params: { [surface]: expect.objectContaining({ id: session.id, ucp: expect.objectContaining({ version: session.version }), line_items: expect.any(Array), totals: expect.any(Array) }) },
                }]);
        });

        test(`the embedded ${surface}, loaded with a ${versionParameter} it was not created with, sends ${methodPrefix}.error instead of the handshake`, async ({ TestDataService, UcpAgent, browser }) => {
            const session = await createEmbeddedSession(TestDataService, UcpAgent, surface);

            const trustedHost = await openInEmbeddingHost(browser, TRUSTED_HOST_ORIGIN, withHostParameters(session.url, { [versionParameter]: OTHER_UCP_VERSION }));

            await expect.poll(() => receivedMessages(trustedHost), `the messages the embedded ${surface} posted to the host`).toEqual([{
                jsonrpc: '2.0',
                method: `${methodPrefix}.error`,
                params: { error: expect.objectContaining({ ucp: { version: session.version, status: 'error' }, messages: [expect.objectContaining({ type: 'error', code: 'version_unsupported', severity: 'unrecoverable' })] }) },
            }]);
        });

        test(`the embedded ${surface} takes the color scheme from ${colorSchemeParameter}`, async ({ TestDataService, UcpAgent, page }) => {
            const session = await createEmbeddedSession(TestDataService, UcpAgent, surface);

            await page.goto(withHostParameters(session.url, { [colorSchemeParameter]: 'dark' }));

            await expect(page.locator('html')).toHaveAttribute('data-color-scheme', 'dark');
            await expect(page.locator('html')).toHaveCSS('color-scheme', 'dark');
        });
    }

    test('a host that may frame the page but is no allowed origin receives no message', async ({ TestDataService, UcpAgent, browser }) => {
        const session = await createEmbeddedSession(TestDataService, UcpAgent, 'checkout');
        const embeddedUrl = withHostParameters(session.url, { ec_version: session.version });

        const framingOnlyHost = await openInEmbeddingHost(browser, FRAMING_ONLY_HOST_ORIGIN, embeddedUrl);
        await expect(framingOnlyHost.page.frameLocator('iframe').getByRole('heading', { name: 'Checkout session' })).toBeVisible();

        const trustedHost = await openInEmbeddingHost(browser, TRUSTED_HOST_ORIGIN, embeddedUrl);
        await readyRequest(trustedHost, 'ec.ready');

        expect(await framingOnlyHost.receivedMessages()).toEqual([]);
    });

    test('a trusted host that frames the page without a referrer still receives ec.ready', async ({ TestDataService, UcpAgent, browser }) => {
        const session = await createEmbeddedSession(TestDataService, UcpAgent, 'checkout');

        const trustedHost = await openInEmbeddingHost(browser, TRUSTED_HOST_ORIGIN, withHostParameters(session.url, { ec_version: session.version }), { referrerPolicy: 'no-referrer' });

        await readyRequest(trustedHost, 'ec.ready');
    });

    test('a sibling frame on the trusted origin can neither complete the handshake nor get an answer', async ({ TestDataService, UcpAgent, browser }) => {
        const session = await createEmbeddedSession(TestDataService, UcpAgent, 'checkout');
        const trustedHost = await openInEmbeddingHost(browser, TRUSTED_HOST_ORIGIN, withHostParameters(session.url, { ec_version: session.version }), { withSiblingFrame: true });
        const ready = await readyRequest(trustedHost, 'ec.ready');

        await trustedHost.postFromSiblingFrame({ jsonrpc: '2.0', id: ready.id, result: { ucp: { version: session.version, status: 'success' } } });
        await trustedHost.postFromSiblingFrame({ jsonrpc: '2.0', id: 'sibling-request', method: 'ec.unknown', params: {} });
        await trustedHost.postFromHost({ jsonrpc: '2.0', id: 'host-request', method: 'ec.unknown', params: {} });

        // A request the page does not implement is a transport error (embedded-protocol.md, "Transport Errors").
        await expect.poll(async () => (await receivedMessages(trustedHost)).filter(message => message.method === undefined), 'the answer to the host\'s request')
            .toEqual([{ jsonrpc: '2.0', id: 'host-request', error: { code: -32601, message: 'Method not found.' } }]);
        expect((await receivedMessages(trustedHost)).map(message => message.method), 'the sibling\'s response, sent first, did not start the checkout').toEqual(['ec.ready', undefined]);
    });

    test('a host that upgrades the channel gets a new ec.ready and ec.start over the transferred port', async ({ TestDataService, UcpAgent, browser }) => {
        const session = await createEmbeddedSession(TestDataService, UcpAgent, 'checkout');
        const trustedHost = await openInEmbeddingHost(browser, TRUSTED_HOST_ORIGIN, withHostParameters(session.url, { ec_version: session.version }));
        const ready = await readyRequest(trustedHost, 'ec.ready');

        await trustedHost.page.locator('iframe[title="Embedded checkout"]').evaluate((iframe, { readyId, version }) => {
            const scope = globalThis as unknown as HostScope;
            const channel = new scope.MessageChannel();
            scope.portMessages = [];
            channel.port1.onmessage = (event) => {
                scope.portMessages.push(event.data);
                if (event.data.method === 'ec.ready') {
                    channel.port1.postMessage({ jsonrpc: '2.0', id: event.data.id, result: { ucp: { version, status: 'success' } } });
                }
            };
            const embeddedWindow = (iframe as unknown as { contentWindow: { postMessage(message: unknown, targetOrigin: string, transfer: unknown[]): void } }).contentWindow;
            embeddedWindow.postMessage({ jsonrpc: '2.0', id: readyId, result: { ucp: { version, status: 'success' }, upgrade: { port: channel.port2 } } }, '*', [channel.port2]);
        }, { readyId: ready.id, version: session.version });

        const portMethods = () => trustedHost.page.evaluate(() => (globalThis as unknown as HostScope).portMessages.map(message => message.method));
        await expect.poll(portMethods, 'the messages over the upgraded channel').toEqual(['ec.ready', 'ec.start']);
        expect((await receivedMessages(trustedHost)).map(message => message.method), 'nothing more over window.postMessage').toEqual(['ec.ready']);
    });
});
