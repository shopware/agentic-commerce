<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Order;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Event\OrderStateMachineStateChangeEvent;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Swag\AgenticCommerce\System\SalesChannel\AbstractSalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Swag\AgenticCommerce\Ucp\Order\OrderStateSubscriber;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessage;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[CoversClass(OrderStateSubscriber::class)]
final class OrderStateSubscriberTest extends TestCase
{
    #[Test]
    public function testItListensToEveryOrderStatePaymentStateAndDeliveryState(): void
    {
        $events = array_keys(OrderStateSubscriber::getSubscribedEvents());

        self::assertContains('state_enter.order.state.in_progress', $events);
        self::assertContains('state_enter.order.state.cancelled', $events);
        self::assertContains('state_enter.order_transaction.state.paid', $events);
        self::assertContains('state_enter.order_transaction.state.refunded', $events);
        self::assertContains('state_enter.order_delivery.state.shipped', $events);
        self::assertContains('state_enter.order_delivery.state.returned', $events);
        self::assertCount(22, $events);
    }

    #[Test]
    public function testAStateChangeQueuesTheOrderWebhook(): void
    {
        $queued = [];
        $completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $completionStore->method('completedCheckoutId')->willReturn('checkout-1');
        $completionStore->method('orderPlatform')->willReturn(new OrderPlatform('scope', 'https://platform.test/webhooks', 'https://shop.test'));
        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(static function (object $message) use (&$queued): Envelope {
            $queued[] = $message;

            return new Envelope($message);
        });
        $subscriber = new OrderStateSubscriber(new OrderWebhookEmitter(
            $completionStore,
            new UcpConfigService($this->createMock(UcpConfigRepositoryInterface::class), $this->createMock(LegacyConfigStoreInterface::class)),
            new SalesChannelViewProvider($this->createMock(EntityRepository::class), $this->createMock(AbstractSalesChannelTypeResolver::class)),
            $messageBus,
        ));
        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setSalesChannelId('sales-channel-1');

        $subscriber->onOrderStateChanged(new OrderStateMachineStateChangeEvent('state_enter.order.state.in_progress', $order, Context::createDefaultContext()));

        self::assertEquals([new OrderWebhookMessage('order-1', 'sales-channel-1', 'https://platform.test/webhooks', 'https://shop.test')], $queued);
    }
}
