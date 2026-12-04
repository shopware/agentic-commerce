<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Capability;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Enum\UcpCapability;
use Ucp\Sdk\Kernel\Operation\CapabilityModuleInterface;
use Ucp\Sdk\Kernel\Operation\OperationCall;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * Advertises `dev.ucp.shopping.fulfillment`. The extension adds the `fulfillment` member to the
 * checkout and defines no operation of its own (`shopping/extensions/fulfillment.md`), so the module
 * registers none: `ShopwareCheckoutGateway` reads and writes the member. The SDK ships the same
 * kind of module for the discount extension (`DiscountModule`), but none for fulfillment.
 *
 * @internal
 */
#[Package('checkout')]
final class FulfillmentModule implements CapabilityModuleInterface
{
    public function capabilities(): array
    {
        return [UcpCapability::Fulfillment->value];
    }

    public function operations(): array
    {
        return [];
    }

    public function execute(OperationCall $call, object|array $command, RequestContext $context): never
    {
        throw new \LogicException(\sprintf('The fulfillment capability has no operations, "%s" cannot be routed to it.', $call->operation));
    }
}
