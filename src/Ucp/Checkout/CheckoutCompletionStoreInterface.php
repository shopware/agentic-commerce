<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;

/** @internal */
#[Package('checkout')]
interface CheckoutCompletionStoreInterface
{
    /**
     * @param OrderPlatform|null $platform the platform that completed the checkout, or for an order the buyer placed the platform that created it; null when no request named one
     */
    public function complete(string $checkoutId, string $orderId, ?OrderPlatform $platform = null): void;

    /**
     * @phpstan-impure a concurrent completion can write the row between two calls
     */
    public function completedOrderId(string $checkoutId): ?string;

    public function completedCheckoutId(string $orderId): ?string;

    /**
     * The platform that completed the checkout of an order, or null when the order was not placed
     * by a checkout completion, or the completion predates recording it.
     */
    public function orderPlatform(string $orderId): ?OrderPlatform;
}
