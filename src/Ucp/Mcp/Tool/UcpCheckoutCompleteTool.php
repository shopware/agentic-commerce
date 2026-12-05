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
 * Unlike the other mutating tools this one has no `dryRun`: completing runs Shopware's payment
 * handling and order flows, whose outbound effects a rolled-back transaction does not recall, and
 * the kernel cannot preview an operation without running it. See docs/mcp-dry-run.md.
 *
 * @internal
 */
#[McpTool(name: self::NAME, title: 'UCP Checkout Complete', description: 'Complete a checkout session through the shared UCP checkout capability: this places the order and takes payment, so call it only once the buyer has confirmed the purchase. There is no dry run; read the checkout with get_checkout first and complete it only when its status is ready_for_complete. The checkout parameter is the UCP complete_checkout request and must carry "payment" with an instrument whose handler_id is a payment handler the business profile advertises; otherwise no order is placed and the checkout keeps its status with a payment_failed message. UCP requires meta["idempotency-key"] on this call.')]
#[McpToolGroup(UcpMcpToolset::NAME)]
#[Package('checkout')]
final class UcpCheckoutCompleteTool
{
    public const NAME = 'complete_checkout';

    public function __construct(
        private readonly UcpMcpToolContext $toolContext,
    ) {
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $checkout
     */
    #[Schema(properties: ['meta' => UcpMcpToolset::META_SCHEMA, 'checkout' => ['type' => 'object']])]
    public function __invoke(array $meta, string $id, array $checkout): McpToolResult|string
    {
        return $this->toolContext->call(self::NAME, false);
    }
}
