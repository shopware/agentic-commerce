import { expect, test } from '@fixtures/AcceptanceTest';
import type { FixtureTypes } from '@fixtures/AcceptanceTest';
import type { APIRequestContext, APIResponse } from '@playwright/test';
import { readUcpProtocolVersion } from '@services/pluginSource';

type UcpAgent = FixtureTypes['UcpAgent'];

const CATALOG_SEARCH_PATH = '/ucp/v1/catalog/search';
const catalogSearch = { body: { query: 'product' } };

interface SignatureDeviation {
    name: string
    send(agent: UcpAgent): Promise<APIResponse>
}

/** A REST protocol error is flat `{code, content}` (overview/index.md, Transport Bindings; signatures.md, REST Error Response). */
async function expectRestRefusal(response: APIResponse, status: number, code: string): Promise<void> {
    expect(response.status(), await response.text()).toBe(status);
    const body = (await response.json()) as { code?: string, content?: string };
    expect(body.code, await response.text()).toBe(code);
    expect(typeof body.content).toBe('string');
}

const unsignedRequest: SignatureDeviation = {
    name: 'an unsigned request',
    send: agent => agent.unsigned.send('POST', CATALOG_SEARCH_PATH, catalogSearch),
};

const tamperedBody: SignatureDeviation = {
    name: 'a body other than the signed one',
    send: agent => agent.tampered({ tamperBody: Buffer.from(JSON.stringify({ query: 'tampered' }), 'utf8') }).send('POST', CATALOG_SEARCH_PATH, catalogSearch),
};

const invalidSignatures: SignatureDeviation[] = [
    {
        name: 'altered signature bytes',
        send: agent => agent.tampered({ tamperSignatureBytes: true }).send('POST', CATALOG_SEARCH_PATH, catalogSearch),
    },
    {
        name: 'a signature created 400 seconds ago',
        send: agent => agent.tampered({ createdOffsetSeconds: -400 }).send('POST', CATALOG_SEARCH_PATH, catalogSearch),
    },
    {
        name: 'a signature created 400 seconds ahead',
        send: agent => agent.tampered({ createdOffsetSeconds: 400 }).send('POST', CATALOG_SEARCH_PATH, catalogSearch),
    },
];

test.describe('Request signatures @UcpProtocol', () => {
    test('the strict policy accepts a correctly signed request', async ({ TestDataService, UcpAgent }) => {
        const strictChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(strictChannel.salesChannel.id, { signaturePolicy: 'strict' });

        const signedSearchResponse = await UcpAgent.at(strictChannel.url).rest.send('POST', CATALOG_SEARCH_PATH, catalogSearch);

        expect(signedSearchResponse.status(), await signedSearchResponse.text()).toBe(200);
    });

    test('the strict policy accepts a signed query in the order the agent sent it', async ({ TestDataService, UcpAgent }) => {
        const strictChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(strictChannel.salesChannel.id, { signaturePolicy: 'strict' });

        const strictVerdictOnUnsortedQuery = await UcpAgent.at(strictChannel.url).rest.send('POST', CATALOG_SEARCH_PATH, { ...catalogSearch, query: { b: '1', a: '2' } });

        expect(strictVerdictOnUnsortedQuery.status(), await strictVerdictOnUnsortedQuery.text()).toBe(200);
    });

    test(`the strict policy refuses ${unsignedRequest.name} as signature_missing`, async ({ TestDataService, UcpAgent }) => {
        const strictChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(strictChannel.salesChannel.id, { signaturePolicy: 'strict' });

        await expectRestRefusal(await unsignedRequest.send(UcpAgent.at(strictChannel.url)), 401, 'signature_missing');
    });

    test(`the strict policy refuses ${tamperedBody.name} as digest_mismatch`, async ({ TestDataService, UcpAgent }) => {
        const strictChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(strictChannel.salesChannel.id, { signaturePolicy: 'strict' });

        await expectRestRefusal(await tamperedBody.send(UcpAgent.at(strictChannel.url)), 400, 'digest_mismatch');
    });

    for (const invalidSignature of invalidSignatures) {
        test(`the strict policy refuses ${invalidSignature.name} as signature_invalid`, async ({ TestDataService, UcpAgent }) => {
            const strictChannel = await TestDataService.createStorefrontSalesChannel();
            await TestDataService.activateUcp(strictChannel.salesChannel.id, { signaturePolicy: 'strict' });

            await expectRestRefusal(await invalidSignature.send(UcpAgent.at(strictChannel.url)), 401, 'signature_invalid');
        });
    }

    for (const signatureDeviation of [unsignedRequest, tamperedBody, ...invalidSignatures]) {
        test(`the log policy accepts ${signatureDeviation.name}`, async ({ TestDataService, UcpAgent }) => {
            const logChannel = await TestDataService.createStorefrontSalesChannel();
            await TestDataService.activateUcp(logChannel.salesChannel.id, { signaturePolicy: 'log' });

            const logPolicyVerdict = await signatureDeviation.send(UcpAgent.at(logChannel.url));

            expect(logPolicyVerdict.status(), await logPolicyVerdict.text()).toBe(200);
        });
    }
});

const A2A_PATH = '/ucp/a2a';
const a2aTransports = { enabledTransports: ['rest', 'a2a'] };
const a2aHeaders = () => ({ 'X-A2A-Extensions': `https://ucp.dev/${readUcpProtocolVersion()}/specification/reference` });

const a2aBody = (parts: Record<string, unknown>[]) => ({
    jsonrpc: '2.0',
    id: crypto.randomUUID(),
    method: 'message/send',
    params: { message: { role: 'user', kind: 'message', messageId: crypto.randomUUID(), contextId: crypto.randomUUID(), parts } },
});

/** A2A `message/send` carrying one UCP action in a data part (shopping/checkout/a2a.md). */
const a2aAction = (action: string, payload: Record<string, unknown> = {}) => ({
    headers: a2aHeaders(),
    body: a2aBody([{ kind: 'data', data: { action, ...payload } }]),
});

const a2aCatalogSearch = () => a2aAction('search_catalog', { query: 'product' });

/** A JSON-RPC refusal: the error's HTTP status, `error.data.code`, and never a result (signatures.md, MCP Error Response). */
async function expectA2aRefusal(response: APIResponse, code: string, status = 401): Promise<void> {
    expect(response.status(), await response.text()).toBe(status);
    const body = (await response.json()) as { result?: unknown, error?: { data?: { code?: string } } };
    expect(body.result, 'a refused call carries no JSON-RPC result').toBeUndefined();
    expect(body.error?.data?.code, await response.text()).toBe(code);
}

async function expectA2aResult(response: APIResponse): Promise<void> {
    expect(response.status(), await response.text()).toBe(200);
    const body = (await response.json()) as { result?: unknown, error?: unknown };
    expect(body.error, await response.text()).toBeUndefined();
    expect(body.result, await response.text()).toBeDefined();
}

/** Signs the call as the agent would, then sends it without one of the signature headers. */
async function sendA2aWithoutHeader(agent: UcpAgent, request: APIRequestContext, header: string): Promise<APIResponse> {
    const signed = await agent.signs('POST', A2A_PATH, a2aCatalogSearch());
    const headers = Object.fromEntries(Object.entries(signed.headers).filter(([name]) => name.toLowerCase() !== header.toLowerCase()));

    return request.fetch(signed.url, { method: signed.method, headers, data: signed.body });
}

test.describe('A2A request signatures @UcpProtocol', () => {
    test('the strict policy accepts a correctly signed A2A call', async ({ TestDataService, UcpAgent }) => {
        const strictChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(strictChannel.salesChannel.id, { ...a2aTransports, signaturePolicy: 'strict' });

        await expectA2aResult(await UcpAgent.at(strictChannel.url).rest.send('POST', A2A_PATH, a2aCatalogSearch()));
    });

    test('the strict policy refuses an unsigned A2A call as signature_missing', async ({ TestDataService, UcpAgent }) => {
        const strictChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(strictChannel.salesChannel.id, { ...a2aTransports, signaturePolicy: 'strict' });

        await expectA2aRefusal(await UcpAgent.at(strictChannel.url).unsigned.send('POST', A2A_PATH, a2aCatalogSearch()), 'signature_missing');
    });

    test('the strict policy refuses unsigned A2A cart and checkout calls and authenticates before resolving the action', async ({ TestDataService, UcpAgent }) => {
        const strictChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(strictChannel.salesChannel.id, { ...a2aTransports, signaturePolicy: 'strict' });
        const product = await TestDataService.createBasicProduct({ visibilities: [{ salesChannelId: strictChannel.salesChannel.id, visibility: 30 }] });
        const agent = UcpAgent.at(strictChannel.url);
        const lineItems = [{ item: { id: product.id }, quantity: 1 }];

        for (const call of [
            a2aAction('create_cart', { line_items: lineItems }),
            a2aAction('create_checkout', { line_items: lineItems }),
            a2aAction('complete_checkout', { id: crypto.randomUUID() }),
            { headers: a2aHeaders(), body: a2aBody([{ kind: 'text', text: 'show me the catalog' }]) },
        ]) {
            await expectA2aRefusal(await agent.unsigned.send('POST', A2A_PATH, call), 'signature_missing');
        }
    });

    test('the strict policy refuses A2A calls whose signature is incomplete or does not verify', async ({ TestDataService, UcpAgent, UcpAgentB, request }) => {
        const strictChannel = await TestDataService.createStorefrontSalesChannel();
        await TestDataService.activateUcp(strictChannel.salesChannel.id, { ...a2aTransports, signaturePolicy: 'strict' });
        const agent = UcpAgent.at(strictChannel.url);
        const tamperedBody = Buffer.from(JSON.stringify(a2aAction('search_catalog', { query: 'tampered' }).body), 'utf8');

        await expectA2aRefusal(await sendA2aWithoutHeader(agent, request, 'Signature'), 'signature_missing');
        await expectA2aRefusal(await sendA2aWithoutHeader(agent, request, 'Signature-Input'), 'signature_missing');
        await expectA2aRefusal(await agent.tampered({ tamperSignatureBytes: true }).send('POST', A2A_PATH, a2aCatalogSearch()), 'signature_invalid');
        await expectA2aRefusal(await agent.tampered({ tamperBody: tamperedBody }).send('POST', A2A_PATH, a2aCatalogSearch()), 'digest_mismatch', 400);
        // Signed with this agent's key while naming another agent's profile, which does not publish that key.
        await expectA2aRefusal(await agent.rest.send('POST', A2A_PATH, { ...a2aCatalogSearch(), headers: { ...a2aHeaders(), 'UCP-Agent': UcpAgentB.identity.agentHeader } }), 'key_not_found');
    });

    for (const signaturePolicy of ['log', 'off']) {
        test(`the ${signaturePolicy} policy accepts an unsigned A2A call`, async ({ TestDataService, UcpAgent }) => {
            const channel = await TestDataService.createStorefrontSalesChannel();
            await TestDataService.activateUcp(channel.salesChannel.id, { ...a2aTransports, signaturePolicy });

            await expectA2aResult(await UcpAgent.at(channel.url).unsigned.send('POST', A2A_PATH, a2aCatalogSearch()));
        });
    }
});
