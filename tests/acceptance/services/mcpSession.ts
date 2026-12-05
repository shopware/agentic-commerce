import { expect } from '@playwright/test';
import type { APIResponse } from '@playwright/test';
import type { FixtureTypes } from '@fixtures/AcceptanceTest';
import type { JsonRpcCallOptions } from '@fixtures/UcpAgent';

/** `/ucp/mcp` proxies core's Store API MCP server, which arrived in 6.7.12.0. */
export const STORE_API_MCP_MISSING = '<6.7.12.0';

export interface McpSession {
    call(method: string, params?: Record<string, unknown>, options?: JsonRpcCallOptions): Promise<APIResponse>
}

/**
 * UCP MCP servers return the UCP response in `structuredContent` (UCP 2026-08-25, overview, "Response
 * Format"), which MCP has carried since revision 2025-06-18. Open a session on that revision to read
 * tool results; earlier revisions get core's legacy text envelope instead.
 */
export const MCP_STRUCTURED_CONTENT_REVISION = '2025-06-18';

export async function openMcpSession(agent: FixtureTypes['UcpAgent'], protocolVersion = '2025-03-26'): Promise<McpSession> {
    const initializeResponse = await agent.mcp.call('initialize', {
        protocolVersion,
        capabilities: {},
        clientInfo: { name: 'ucp-acceptance', version: '1.0.0' },
    });
    expect(initializeResponse.ok(), await initializeResponse.text()).toBeTruthy();
    const sessionId = initializeResponse.headers()['mcp-session-id'];
    expect(sessionId, 'initialize answers with a session id').toEqual(expect.any(String));

    return { call: (method, params, options = {}) => agent.mcp.call(method, params, { ...options, headers: { ...options.headers, 'Mcp-Session-Id': sessionId } }) };
}

/**
 * The UCP response of a tool call: `structuredContent` where the session's revision carries it, the
 * serialized JSON of the text block otherwise.
 *
 * Before 6.7.16.0 core has no `McpToolResult`, so the plugin returns core's legacy
 * `{"success": true, "data": …}` envelope and core passes it on as the only text block (see
 * docs/mcp-dry-run.md); the response is its `data`.
 */
export async function toolOutput(toolCallResponse: APIResponse): Promise<Record<string, unknown>> {
    const { result } = (await toolCallResponse.json()) as { result?: { structuredContent?: Record<string, unknown>, content?: { text?: string }[] } };
    if (result?.structuredContent) {
        return result.structuredContent;
    }

    const text = JSON.parse(result?.content?.[0]?.text ?? '{}') as Record<string, unknown>;
    const legacyData = text.success === true ? text.data : undefined;

    return typeof legacyData === 'object' && legacyData !== null && !Array.isArray(legacyData) ? legacyData as Record<string, unknown> : text;
}
