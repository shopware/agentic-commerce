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
#[McpTool(name: self::NAME, title: 'UCP Checkout Cancel', description: 'Cancel a checkout session through the shared UCP checkout capability. UCP requires meta["idempotency-key"] on this call. With dryRun=true the request is validated and run without persisting anything; the default false commits, as the UCP binding defines the tool. A dry run spends its idempotency key, so give the commit its own.')]
#[McpToolGroup(UcpMcpToolset::NAME)]
#[Package('checkout')]
final class UcpCheckoutCancelTool
{
    public const NAME = 'cancel_checkout';

    public function __construct(
        private readonly UcpMcpToolContext $toolContext,
    ) {
    }

    /**
     * @param array<string, mixed> $meta
     */
    #[Schema(properties: ['meta' => UcpMcpToolset::META_SCHEMA])]
    public function __invoke(array $meta, string $id, bool $dryRun = false): McpToolResult|string
    {
        return $this->toolContext->call(self::NAME, $dryRun);
    }
}
