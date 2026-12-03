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
#[McpTool(name: self::NAME, title: 'UCP Cart Create', description: 'Create a cart through the shared UCP cart capability. The cart parameter is the UCP create_cart request, for example {"line_items":[{"item":{"id":"product-id"},"quantity":1}]}. Always use dryRun=true (the default) to validate the request without persisting it, then set dryRun=false to commit; the commit is a different call, so give it its own idempotency key.')]
#[McpToolGroup(UcpMcpToolset::NAME)]
#[Package('checkout')]
final class UcpCartCreateTool
{
    public const NAME = 'create_cart';

    public function __construct(
        private readonly UcpMcpToolContext $toolContext,
    ) {
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $cart
     */
    #[Schema(properties: ['meta' => UcpMcpToolset::META_SCHEMA, 'cart' => ['type' => 'object']])]
    public function __invoke(array $meta, array $cart, bool $dryRun = true): McpToolResult|string
    {
        return $this->toolContext->call(self::NAME, $dryRun);
    }
}
