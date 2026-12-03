<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Swag\AgenticCommerce\Ucp\Mcp\UcpMcpToolset;

/**
 * The parameters advertise the UCP MCP binding's arguments; the SDK kernel reads the call from the
 * signed request (see UcpMcpToolContext).
 *
 * @internal
 */
#[McpTool(name: self::NAME, title: 'UCP Catalog Search', description: 'Search the current Store API sales-channel catalog through the same UCP catalog capability used by REST, A2A, and embedded flows. The catalog parameter is the UCP search_catalog request, for example {"query":"shoes","pagination":{"limit":10}}.')]
#[McpToolGroup(UcpMcpToolset::NAME)]
#[Package('inventory')]
final class UcpCatalogSearchTool
{
    public const NAME = 'search_catalog';

    public function __construct(
        private readonly UcpMcpToolContext $toolContext,
    ) {
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $catalog
     */
    #[Schema(properties: ['meta' => UcpMcpToolset::META_SCHEMA, 'catalog' => ['type' => 'object']])]
    public function __invoke(array $meta, array $catalog): McpToolResult|string
    {
        return $this->toolContext->call(self::NAME);
    }
}
