<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/**
 * An order webhook waiting in the message queue, so that no request waits for the agent platform.
 *
 * @internal
 */
#[Package('after-sales')]
final class OrderWebhookMessage implements AsyncMessageInterface
{
    /**
     * @param array<string, mixed> $payload
     * @param string               $baseUri the shop URL the order was addressed with; the profile under it names the signing keys
     */
    public function __construct(
        public readonly string $targetUrl,
        public readonly string $event,
        public readonly string $orderId,
        public readonly array $payload,
        public readonly string $salesChannelId,
        public readonly string $baseUri,
    ) {
    }
}
