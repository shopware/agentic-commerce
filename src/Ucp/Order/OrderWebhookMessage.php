<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/**
 * An order webhook waiting to be sent. It carries ids rather than the order: the handler sends the
 * order as it is when the message is handled, the current-state snapshot `shopping/order/index.md`
 * ("Events") asks for.
 *
 * @internal
 */
#[Package('after-sales')]
final class OrderWebhookMessage implements AsyncMessageInterface
{
    /**
     * @param string $businessBaseUri the base URI of the business profile the order was placed with
     */
    public function __construct(
        public readonly string $orderId,
        public readonly string $salesChannelId,
        public readonly string $targetUrl,
        public readonly string $businessBaseUri,
    ) {
    }
}
