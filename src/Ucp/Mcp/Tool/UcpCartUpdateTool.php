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
#[McpTool(name: self::NAME, title: 'UCP Cart Update', description: 'Set or change the quantity of a line item, add, remove, or replace the line items, or apply discount codes, in an existing cart through the shared UCP cart capability. Use this, NOT get_cart, for any change to the cart. The cart parameter is the UCP update_cart request: it carries the complete "line_items" array, and "discounts":{"codes":[...]} to apply codes; the cart id travels as the id parameter. line_items replaces the cart contents rather than patching them, so always resend every line you want to keep. With dryRun=true the request is validated and run without persisting anything; the default false commits, as the UCP binding defines the tool. A dry run spends its idempotency key, so give the commit its own.')]
#[McpToolGroup(UcpMcpToolset::NAME)]
#[Package('checkout')]
final class UcpCartUpdateTool
{
    public const NAME = 'update_cart';

    public function __construct(
        private readonly UcpMcpToolContext $toolContext,
    ) {
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $cart
     */
    #[Schema(properties: ['meta' => UcpMcpToolset::META_SCHEMA, 'cart' => ['type' => 'object']])]
    public function __invoke(array $meta, string $id, array $cart, bool $dryRun = false): McpToolResult|string
    {
        return $this->toolContext->call(self::NAME, $dryRun);
    }
}
