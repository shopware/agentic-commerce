import { expect } from '@playwright/test';
import type { Browser, Response } from '@playwright/test';
import type { ShoppingRoute } from './shoppingRoutes';
import type { UcpProfileDocument } from './UcpTestDataService';

const ignoreHTTPSErrors = ['1', 'true'].includes(process.env.SHOPWARE_PLAYWRIGHT_IGNORE_HTTPS_ERRORS ?? '');

const OWN_HOST_REQUIREMENT = 'A channel on a host of its own needs the web server to answer any Host (a catch-all vhost) '
  + 'and TRUSTED_HOSTS, when set, to admit *.ucp-acceptance.test.';

/**
 * The real `/.well-known/ucp` of a channel, fetched like an agent would, in a fresh browser context
 * so the browser cache plays no part. Shopware's HTTP cache still serves the document for up to 60
 * seconds, so read it after the change under test, not before. A browser is needed: only it resolves
 * the per-channel hosts of `createStorefrontSalesChannelOnOwnHost()`.
 */
export async function fetchDiscoveryDocument(browser: Browser, baseUrl: string, version?: string): Promise<UcpProfileDocument> {
    return (await fetchDiscoveryResponse(browser, baseUrl, version)).document;
}

/** `version` reads the profile of that protocol version (`/.well-known/ucp/{version}`) instead of the primary one. */
export async function fetchDiscoveryResponse(browser: Browser, baseUrl: string, version?: string): Promise<{ headers: Record<string, string>, document: UcpProfileDocument }> {
    return readDiscoveryResponse(browser, baseUrl, async (response) => {
        expect(response.ok(), `${await response.text()}\nIf the host is not served: ${OWN_HOST_REQUIREMENT}`).toBeTruthy();

        return { headers: response.headers(), document: (await response.json()) as UcpProfileDocument };
    }, version);
}

export async function fetchRawDiscoveryResponse(browser: Browser, baseUrl: string): Promise<{ status: number, body: string }> {
    return readDiscoveryResponse(browser, baseUrl, async response => ({ status: response.status(), body: await response.text() }));
}

/** Sent from a page because only the browser resolves the hosts of `createStorefrontSalesChannelOnOwnHost()`. */
export async function fetchAnswerByRoute(browser: Browser, baseUrl: string, routes: ShoppingRoute[]): Promise<Record<string, { status: number, contentType: string }>> {
    return readDiscoveryResponse(browser, baseUrl, async (profilePageResponse) => {
        const page = profilePageResponse.frame().page();
        const answerByRoute: Record<string, { status: number, contentType: string }> = {};
        for (const route of routes) {
            answerByRoute[`${route.method} ${route.path}`] = await page.evaluate(async ({ method, path, body }) => {
                const routeAnswer = await fetch(path, {
                    method,
                    headers: { 'Content-Type': 'application/json' },
                    body: body === undefined ? undefined : JSON.stringify(body),
                });

                return { status: routeAnswer.status, contentType: routeAnswer.headers.get('content-type') ?? '' };
            }, route);
        }

        return answerByRoute;
    });
}

export async function fetchAgentCard(browser: Browser, baseUrl: string): Promise<Record<string, unknown>> {
    return readPageResponse(browser, `${baseUrl.replace(/\/+$/, '')}/.well-known/agent-card.json`, async (agentCardResponse) => {
        expect(agentCardResponse.ok(), `${await agentCardResponse.text()}\nIf the host is not served: ${OWN_HOST_REQUIREMENT}`).toBeTruthy();

        return (await agentCardResponse.json()) as Record<string, unknown>;
    });
}

export async function fetchStorefrontLinkHeader(browser: Browser, baseUrl: string): Promise<string> {
    return readPageResponse(browser, `${baseUrl.replace(/\/+$/, '')}/`, async (homePageResponse) => {
        expect(homePageResponse.ok(), `${await homePageResponse.text()}\nIf the host is not served: ${OWN_HOST_REQUIREMENT}`).toBeTruthy();

        return (await homePageResponse.allHeaders()).link ?? '';
    });
}

export async function fetchChannelFileText(browser: Browser, baseUrl: string, fileName: string): Promise<string> {
    return readPageResponse(browser, `${baseUrl.replace(/\/+$/, '')}/${fileName}`, async (fileResponse) => {
        expect(fileResponse.ok(), `${await fileResponse.text()}\nIf the host is not served: ${OWN_HOST_REQUIREMENT}`).toBeTruthy();

        return fileResponse.text();
    });
}

async function readDiscoveryResponse<T>(browser: Browser, baseUrl: string, toResult: (response: Response) => T | Promise<T>, version?: string): Promise<T> {
    return readPageResponse(browser, `${baseUrl.replace(/\/+$/, '')}/.well-known/ucp${version === undefined ? '' : `/${version}`}`, toResult);
}

async function readPageResponse<T>(browser: Browser, url: string, toResult: (response: Response) => T | Promise<T>): Promise<T> {
    const context = await browser.newContext({ ignoreHTTPSErrors });
    try {
        const page = await context.newPage();
        const response = await page.goto(url).catch((error: unknown) => {
            throw new Error(`${url} is not reachable. ${OWN_HOST_REQUIREMENT}\n${String(error)}`);
        });
        expect(response, `no response for ${url}`).not.toBeNull();

        return await toResult(response!);
    }
    finally {
        await context.close();
    }
}

/** Transports a profile advertises services on. */
export function advertisedTransports(profile: UcpProfileDocument['ucp']): string[] {
    return Object.values(profile.services).flat().map(service => service.transport).sort();
}

/**
 * Every endpoint a profile advertises. An embedded binding carries none: the business schema
 * requires `endpoint` for REST, MCP and A2A only (`service.json#/$defs/business_schema`), and the
 * overview's business profile example publishes the embedded binding without one.
 */
export function advertisedEndpoints(profile: UcpProfileDocument['ucp']): string[] {
    return Object.values(profile.services).flat().flatMap(service => service.endpoint === undefined ? [] : [service.endpoint]);
}
