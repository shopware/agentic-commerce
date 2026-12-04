<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Provider;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCheckoutGateway;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\CheckoutCompleteCommand;
use Ucp\Sdk\Domain\Checkout\CheckoutCreateCommand;
use Ucp\Sdk\Domain\Checkout\CheckoutUpdateCommand;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\CheckoutProviderInterface;

/**
 * A checkout is a Shopware cart under its own context token, which is also its UCP id; see
 * `ShopwareCheckoutGateway`. Discount codes are applied as promotion line items, the same way
 * `ShopwareCartProvider` applies them, so the checkout reports the totals Shopware recalculated.
 *
 * A Shopware 4xx thrown on the way reaches the SDK as `ShopwareRequestRejectedException`, under
 * the UCP code for its status.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareCheckoutProvider implements CheckoutProviderInterface
{
    public function __construct(
        private readonly ShopwareCheckoutGateway $gateway,
    ) {
    }

    public function create(CheckoutCreateCommand $command, RequestContext $context): Checkout
    {
        return ShopwareRequestRejectedException::guard(fn (): Checkout => $this->gateway->create($command, $context));
    }

    public function get(string $id, RequestContext $context): Checkout
    {
        return ShopwareRequestRejectedException::guard(fn (): Checkout => $this->gateway->get($id, $context));
    }

    public function update(CheckoutUpdateCommand $command, RequestContext $context): Checkout
    {
        return ShopwareRequestRejectedException::guard(fn (): Checkout => $this->gateway->update($command, $context));
    }

    public function complete(CheckoutCompleteCommand $command, RequestContext $context): Checkout
    {
        return ShopwareRequestRejectedException::guard(fn (): Checkout => $this->gateway->complete($command, $context));
    }

    public function cancel(string $id, RequestContext $context): Checkout
    {
        return ShopwareRequestRejectedException::guard(fn (): Checkout => $this->gateway->cancel($id, $context));
    }
}
