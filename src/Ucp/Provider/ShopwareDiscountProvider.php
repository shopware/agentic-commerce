<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Provider;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Cart\Cart;
use Ucp\Sdk\Domain\Cart\Discounts;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\DiscountProviderInterface;

/**
 * Reports the discounts the cart provider already applied.
 *
 * The SDK calls this after the cart provider returned, with the finished cart, and attaches only
 * the `Discounts` it answers; the cart's totals stay as they were. In Shopware a code is a
 * promotion line item, and only adding it to the cart recalculates the totals, so the codes are
 * applied by ShopwareCartProvider and this provider must not apply them a second time.
 *
 * It still has to exist: without a DiscountProviderInterface service the SDK does not advertise
 * the discount capability.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareDiscountProvider implements DiscountProviderInterface
{
    public function apply(Cart $cart, array $codes, RequestContext $context): Discounts
    {
        return $cart->discounts ?? new Discounts($codes);
    }
}
