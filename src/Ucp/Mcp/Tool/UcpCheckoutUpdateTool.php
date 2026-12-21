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
#[McpTool(name: self::NAME, title: 'UCP Checkout Update', description: 'Update a checkout session through the shared UCP checkout capability. The checkout parameter is the UCP update_checkout request; the checkout id travels as the id parameter and must not appear inside checkout. Update is a full replacement: "line_items" is required and replaces the checkout contents, so resend every line you want to keep even when you only mean to change the buyer, the fulfillment or the discount codes. Every entry of "fulfillment.methods" needs its "type" and "line_item_ids" as get_checkout returns them; to choose a shipping option, send that method with "selected_option_id" set on its group, e.g. {"methods": [{"id": "shipping", "type": "shipping", "line_item_ids": [...], "groups": [{"id": "shipping", "selected_option_id": "<option id from get_checkout>"}]}]}. With dryRun=true the request is validated and run without persisting anything; the default false commits, as the UCP binding defines the tool. A dry run spends its idempotency key, so give the commit its own.')]
#[McpToolGroup(UcpMcpToolset::NAME)]
#[Package('checkout')]
final class UcpCheckoutUpdateTool
{
    public const NAME = 'update_checkout';

    public function __construct(
        private readonly UcpMcpToolContext $toolContext,
    ) {
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $checkout
     */
    #[Schema(properties: ['meta' => UcpMcpToolset::META_SCHEMA, 'checkout' => ['type' => 'object']])]
    public function __invoke(array $meta, string $id, array $checkout, bool $dryRun = false): McpToolResult|string
    {
        return $this->toolContext->call(self::NAME, $dryRun);
    }
}
