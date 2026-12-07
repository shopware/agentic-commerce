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
#[McpTool(name: self::NAME, title: 'UCP Get Product', description: 'Load one product with its variants and option availability from the current Store API sales-channel catalog through the shared UCP catalog capability. The catalog parameter is the UCP get_product request, for example {"id":"product-id","selected":[{"name":"Color","label":"Red"}]}.')]
#[McpToolGroup(UcpMcpToolset::NAME)]
#[Package('inventory')]
final class UcpCatalogGetProductTool
{
    public const NAME = 'get_product';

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
