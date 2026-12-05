<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;

/** @internal */
#[Package('checkout')]
final class DoctrineDbalCheckoutCompletionStore implements CheckoutCompletionStoreInterface
{
    private const TABLE = 'swag_agentic_commerce_ucp_checkout_completion';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function complete(string $checkoutId, string $orderId, ?OrderPlatform $platform = null): void
    {
        $this->connection->insert(self::TABLE, [
            'checkout_id' => $checkoutId,
            'order_id' => Uuid::fromHexToBytes($orderId),
            'order_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'platform_scope' => $platform?->scope,
            'order_webhook_url' => $platform?->webhookUrl,
            'business_base_uri' => $platform?->businessBaseUri,
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    public function orderPlatform(string $orderId): ?OrderPlatform
    {
        $row = $this->connection->fetchAssociative(
            \sprintf(
                'SELECT platform_scope, order_webhook_url, business_base_uri FROM `%s` WHERE order_id = :orderId',
                self::TABLE,
            ),
            ['orderId' => Uuid::fromHexToBytes($orderId)],
        );

        if (false === $row) {
            return null;
        }

        $scope = $row['platform_scope'] ?? null;
        $baseUri = $row['business_base_uri'] ?? null;
        $webhookUrl = $row['order_webhook_url'] ?? null;

        if (!\is_string($scope) || '' === $scope || !\is_string($baseUri) || '' === $baseUri) {
            return null;
        }

        return new OrderPlatform($scope, \is_string($webhookUrl) && '' !== $webhookUrl ? $webhookUrl : null, $baseUri);
    }

    public function completedOrderId(string $checkoutId): ?string
    {
        $row = $this->connection->fetchAssociative(
            \sprintf(
                'SELECT LOWER(HEX(order_id)) AS order_id FROM `%s` WHERE checkout_id = :checkoutId',
                self::TABLE,
            ),
            ['checkoutId' => $checkoutId],
        );

        if (false === $row) {
            return null;
        }

        $orderId = $row['order_id'] ?? null;

        return \is_string($orderId) && '' !== $orderId ? $orderId : null;
    }

    public function completedCheckoutId(string $orderId): ?string
    {
        $row = $this->connection->fetchAssociative(
            \sprintf(
                'SELECT checkout_id FROM `%s` WHERE order_id = :orderId',
                self::TABLE,
            ),
            ['orderId' => Uuid::fromHexToBytes($orderId)],
        );

        if (false === $row) {
            return null;
        }

        $checkoutId = $row['checkout_id'] ?? null;

        return \is_string($checkoutId) && '' !== $checkoutId ? $checkoutId : null;
    }
}
