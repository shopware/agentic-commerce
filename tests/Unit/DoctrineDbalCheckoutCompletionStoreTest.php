<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\AgenticCommerce\Ucp\Checkout\DoctrineDbalCheckoutCompletionStore;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;

/**
 * @internal
 */
#[CoversClass(DoctrineDbalCheckoutCompletionStore::class)]
final class DoctrineDbalCheckoutCompletionStoreTest extends TestCase
{
    private const TABLE = 'swag_agentic_commerce_ucp_checkout_completion';
    private const CHECKOUT_ID = 'checkout-token';
    private const ORDER_ID = '00000000000000000000000000000002';

    #[Test]
    public function testCompleteInsertsRecord(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())
            ->method('insert')
            ->with(
                self::TABLE,
                static::callback(static function (array $payload): bool {
                    static::assertSame(self::CHECKOUT_ID, $payload['checkout_id']);
                    static::assertSame(Uuid::fromHexToBytes(self::ORDER_ID), $payload['order_id']);
                    static::assertSame(Uuid::fromHexToBytes(Defaults::LIVE_VERSION), $payload['order_version_id']);
                    static::assertArrayNotHasKey('sales_channel_id', $payload);
                    static::assertNull($payload['platform_scope']);
                    static::assertIsString($payload['created_at']);

                    return true;
                }),
            );

        (new DoctrineDbalCheckoutCompletionStore($connection))->complete(self::CHECKOUT_ID, self::ORDER_ID);
    }

    #[Test]
    public function testCompleteRecordsThePlatformThatCompletedTheCheckout(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())
            ->method('insert')
            ->with(
                self::TABLE,
                static::callback(static function (array $payload): bool {
                    static::assertSame('scope-hash', $payload['platform_scope']);
                    static::assertSame('https://platform.example/webhooks', $payload['order_webhook_url']);
                    static::assertSame('https://shop.example', $payload['business_base_uri']);

                    return true;
                }),
            );

        (new DoctrineDbalCheckoutCompletionStore($connection))->complete(
            self::CHECKOUT_ID,
            self::ORDER_ID,
            new OrderPlatform('scope-hash', 'https://platform.example/webhooks', 'https://shop.example'),
        );
    }

    #[Test]
    public function testOrderPlatformReadsTheRecordedPlatform(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())
            ->method('fetchAssociative')
            ->with(static::stringContains(self::TABLE), ['orderId' => Uuid::fromHexToBytes(self::ORDER_ID)])
            ->willReturn(['platform_scope' => 'scope-hash', 'order_webhook_url' => null, 'business_base_uri' => 'https://shop.example']);

        static::assertEquals(
            new OrderPlatform('scope-hash', null, 'https://shop.example'),
            (new DoctrineDbalCheckoutCompletionStore($connection))->orderPlatform(self::ORDER_ID),
        );
    }

    #[Test]
    public function testOrderPlatformIsNullForACompletionThatPredatesRecordingIt(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(['platform_scope' => null, 'order_webhook_url' => null, 'business_base_uri' => null]);

        static::assertNull((new DoctrineDbalCheckoutCompletionStore($connection))->orderPlatform(self::ORDER_ID));
    }

    #[Test]
    public function testCompletedOrderIdReturnsNullWhenNoRecord(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false);

        static::assertNull((new DoctrineDbalCheckoutCompletionStore($connection))->completedOrderId(self::CHECKOUT_ID));
    }

    #[Test]
    public function testCompletedOrderIdReturnsStoredOrderId(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())
            ->method('fetchAssociative')
            ->with(
                static::stringContains(self::TABLE),
                ['checkoutId' => self::CHECKOUT_ID],
            )
            ->willReturn(['order_id' => self::ORDER_ID]);

        static::assertSame(self::ORDER_ID, (new DoctrineDbalCheckoutCompletionStore($connection))->completedOrderId(self::CHECKOUT_ID));
    }

    #[Test]
    public function testCompletedCheckoutIdReturnsStoredCheckoutId(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())
            ->method('fetchAssociative')
            ->with(
                static::stringContains(self::TABLE),
                ['orderId' => Uuid::fromHexToBytes(self::ORDER_ID)],
            )
            ->willReturn(['checkout_id' => self::CHECKOUT_ID]);

        static::assertSame(self::CHECKOUT_ID, (new DoctrineDbalCheckoutCompletionStore($connection))->completedCheckoutId(self::ORDER_ID));
    }
}
