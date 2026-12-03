<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Mcp;

use Shopware\Core\Framework\Log\Package;

/**
 * The UCP tools must not join core's `discovery` group, because core advertises that group on every
 * Store API connection.
 *
 * @internal
 */
#[Package('checkout')]
final class UcpMcpToolset
{
    public const NAME = 'ucp';

    /** A literal, because core's `McpToolsetRegistry::QUERY_PARAMETER` is missing before 6.7.16.0. */
    public const QUERY_PARAMETER = 'toolsets';

    /**
     * The `meta` argument every UCP tool takes, as the UCP MCP binding (`mcp.openrpc.json`) defines it.
     */
    public const META_SCHEMA = [
        'type' => 'object',
        'description' => 'UCP request metadata. "ucp-agent.profile" is the URL of the platform profile; "idempotency-key" makes a write safe to retry.',
        'required' => ['ucp-agent'],
        'properties' => [
            'ucp-agent' => [
                'type' => 'object',
                'required' => ['profile'],
                'properties' => ['profile' => ['type' => 'string', 'format' => 'uri']],
            ],
            'idempotency-key' => ['type' => 'string', 'format' => 'uuid'],
        ],
    ];

    private const ALL_TOOLSETS_CONSTANT = 'Shopware\\Core\\Framework\\Mcp\\McpToolsetRegistry::ALL_TOOLSETS';

    /** Literals, so this file still loads on lines without the classes. */
    private const TOOL_RESULT_CLASS = 'Shopware\\Core\\Framework\\Mcp\\Result\\McpToolResult';

    private const TOOL_RESULT_RENDERER_CLASS = 'Shopware\\Core\\Framework\\Mcp\\Result\\McpToolResultRenderer';

    public static function coreSupportsConnectTimeToolsets(): bool
    {
        return \defined(self::ALL_TOOLSETS_CONSTANT);
    }

    /**
     * Whether core takes a `McpToolResult` from a tool (from 6.7.16.0). Before that the UCP tools
     * return the `{"success": …}` string, which core deprecates once it has the result.
     *
     * The renderer is checked too because the tests declare a `McpToolResult` stub on older lanes,
     * and that stub must not make a kernel booted in the same process return results it cannot render.
     */
    public static function coreSupportsToolResults(): bool
    {
        return class_exists(self::TOOL_RESULT_CLASS) && class_exists(self::TOOL_RESULT_RENDERER_CLASS);
    }
}
