<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Framework\Log\Package;

/**
 * One Shopware shipping method as a fulfillment option of the checkout: its id, its name, what it
 * costs this cart in minor units, and the delivery window Shopware estimates for it.
 *
 * @internal
 */
#[Package('checkout')]
final class ShippingOption
{
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly int $amount,
        public readonly ?\DateTimeImmutable $earliest = null,
        public readonly ?\DateTimeImmutable $latest = null,
    ) {
    }
}
