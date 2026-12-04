<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Cart\Cart as ShopwareCart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryDate;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractShippingCostRoute;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Ucp\Sdk\Domain\Common\MinorUnits;

/**
 * The shipping methods a checkout can choose from, priced for its cart, and the switch between them.
 *
 * Prices come from Shopware's store-api shipping cost route (`/store-api/shipping-cost/cart`, since
 * 6.7.11), which recalculates the cart once per alternative method without persisting it. Older
 * Shopware versions have no such route, so there the checkout offers the method its context
 * already has, priced by the cart itself. Choosing a method goes through the store-api context
 * switch, as the storefront does.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareShippingOptions
{
    public function __construct(
        private readonly AbstractContextSwitchRoute $contextSwitchRoute,
        private readonly ?AbstractShippingCostRoute $shippingCostRoute = null,
    ) {
    }

    /**
     * Cheapest first, as `shopping/extensions/fulfillment.md` ("Business Responsibilities", ordering)
     * suggests; equal prices keep Shopware's order.
     *
     * @return list<ShippingOption>
     */
    public function forCart(ShopwareCart $cart, SalesChannelContext $context): array
    {
        $currency = $context->getCurrency()->getIsoCode();

        if (null === $this->shippingCostRoute) {
            return $this->selectedMethodOnly($cart, $context, $currency);
        }

        $options = [];
        foreach ($this->shippingCostRoute->shippingCostsCart($cart, $context)->getShippingCosts() as $cost) {
            $options[] = $this->option($cost->shippingMethod, $cost->shippingCost->getTotalPrice(), $cost->deliveryDate, $currency);
        }

        usort($options, static fn (ShippingOption $a, ShippingOption $b): int => $a->amount <=> $b->amount);

        return $options;
    }

    /**
     * Makes the shipping method the one of the context. The context switch persists it, so the
     * context resolved for the token afterwards carries it.
     */
    public function select(string $shippingMethodId, SalesChannelContext $context): void
    {
        if ($context->getShippingMethod()->getId() === $shippingMethodId) {
            return;
        }

        $this->contextSwitchRoute->switchContext(
            new RequestDataBag([SalesChannelContextService::SHIPPING_METHOD_ID => $shippingMethodId]),
            $context,
        );
    }

    /**
     * @return list<ShippingOption>
     */
    private function selectedMethodOnly(ShopwareCart $cart, SalesChannelContext $context, string $currency): array
    {
        $delivery = $cart->getDeliveries()->first();
        if (null === $delivery) {
            return [];
        }

        return [$this->option($context->getShippingMethod(), $cart->getShippingCosts()->getTotalPrice(), $delivery->getDeliveryDate(), $currency)];
    }

    private function option(ShippingMethodEntity $method, float $price, DeliveryDate $deliveryDate, string $currency): ShippingOption
    {
        $name = $method->getTranslation('name') ?? $method->getName();

        return new ShippingOption(
            $method->getId(),
            \is_string($name) && '' !== trim($name) ? $name : $method->getId(),
            MinorUnits::fromMajorUnits($price, $currency),
            $deliveryDate->getEarliest(),
            $deliveryDate->getLatest(),
        );
    }
}
