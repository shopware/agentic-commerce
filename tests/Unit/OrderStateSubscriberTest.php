<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\Event\OrderStateMachineStateChangeEvent;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Swag\AgenticCommerce\Tests\Unit\System\SalesChannel\Fixtures\StaticSalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutWebhookUrlGuard;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareDataMapperInterface;
use Swag\AgenticCommerce\Ucp\Order\DeferredOrderWebhookPublisher;
use Swag\AgenticCommerce\Ucp\Order\OrderStateSubscriber;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Swag\AgenticCommerce\Ucp\Order\WebhookOrderLoader;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Model\Order\OrderView;
use Ucp\Sdk\Model\RequestContext;
use Ucp\Sdk\Model\Webhook\OrderWebhookPayload;
use Ucp\Sdk\Model\Webhook\WebhookDispatchResult;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/** @internal */
#[CoversClass(OrderStateSubscriber::class)]
final class OrderStateSubscriberTest extends TestCase
{
    private const ORDER_ID = '99999999999999999999999999999999';
    private const SALES_CHANNEL_ID = '22222222222222222222222222222222';
    private const CHECKOUT_ID = 'checkout-id';
    private const DEEP_LINK_CODE = 'sQ3-deep-link-code_9';

    #[Test]
    public function testSubscribesToEveryOrderAndPaymentState(): void
    {
        self::assertSame([
            'state_enter.order.state.open' => 'onOrderStateChanged',
            'state_enter.order.state.in_progress' => 'onOrderStateChanged',
            'state_enter.order.state.completed' => 'onOrderStateChanged',
            'state_enter.order.state.cancelled' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.open' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.in_progress' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.unconfirmed' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.reminded' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.authorized' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.paid' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.paid_partially' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.refunded' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.refunded_partially' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.cancelled' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.chargeback' => 'onOrderStateChanged',
            'state_enter.order_transaction.state.failed' => 'onOrderStateChanged',
        ], OrderStateSubscriber::getSubscribedEvents());
    }

    #[Test]
    public function testPaymentStateChangePublishesUpdatedUcpOrder(): void
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setSalesChannelId(self::SALES_CHANNEL_ID);
        $order->setDeepLinkCode(self::DEEP_LINK_CODE);

        $completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $completionStore->method('completedCheckoutId')->willReturn(self::CHECKOUT_ID);

        $mapper = $this->createMock(ShopwareDataMapperInterface::class);
        $mapper->method('toOrderView')->willReturn(new OrderView(self::ORDER_ID, 'EUR', [], []));

        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::once())
            ->method('publish')
            ->with(
                'https://agent.example/webhook',
                static::callback(static fn (OrderWebhookPayload $payload): bool => 'order.updated' === $payload->event),
                static::anything(),
            )
            ->willReturn(new WebhookDispatchResult('https://agent.example/webhook', 200, true));

        $subscriber = new OrderStateSubscriber(
            $completionStore,
            new OrderWebhookEmitter(
                $this->configService(new UcpConfig(
                    profileDomain: 'https://shop.example',
                    webhookUrlOverride: 'https://agent.example/webhook',
                    agentAllowlist: ['agent.example'],
                )),
                $this->guard(),
                $this->salesChannelViewProvider(),
                $this->orderLoader(),
                new OrderPermalinkBuilder(),
                $mapper,
                new DeferredOrderWebhookPublisher(static fn () => $publisher, new RequestStack()),
            ),
        );

        $subscriber->onOrderStateChanged(new OrderStateMachineStateChangeEvent(
            'state_enter.'.OrderTransactionStates::STATE_MACHINE.'.'.OrderTransactionStates::STATE_PAID,
            $order,
            Context::createDefaultContext(),
        ));
    }

    #[Test]
    public function testOrderStateChangePublishesUpdatedUcpOrder(): void
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setSalesChannelId(self::SALES_CHANNEL_ID);
        $order->setDeepLinkCode(self::DEEP_LINK_CODE);

        $completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $completionStore->expects(static::once())
            ->method('completedCheckoutId')
            ->with(self::ORDER_ID)
            ->willReturn(self::CHECKOUT_ID);

        // The webhook carries the same order URL the completion and the read return:
        // Shopware's order page addressed by deep-link code, which is what core's own order
        // mails link to and the one URL that works whether or not the buyer is logged in.
        $permalinkBuilder = new OrderPermalinkBuilder();

        $mapper = $this->createMock(ShopwareDataMapperInterface::class);
        $mapper->expects(static::once())
            ->method('toOrderView')
            ->with($order, 'https://shop.example/account/order/'.self::DEEP_LINK_CODE, self::CHECKOUT_ID)
            ->willReturn(new OrderView(self::ORDER_ID, 'EUR', [], []));

        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::once())
            ->method('publish')
            ->with(
                'https://agent.example/webhook',
                static::callback(static fn (OrderWebhookPayload $payload): bool => 'order.updated' === $payload->event
                    && self::ORDER_ID === $payload->orderId
                    && self::ORDER_ID === $payload->payload['order']['id']),
                static::callback(static fn (RequestContext $context): bool => 'shop.example' === $context->host
                    && self::SALES_CHANNEL_ID === $context->runtimeConfiguration?->tenantIdentifier),
            )
            ->willReturn(new WebhookDispatchResult('https://agent.example/webhook', 200, true));

        $subscriber = new OrderStateSubscriber(
            $completionStore,
            new OrderWebhookEmitter(
                $this->configService(new UcpConfig(
                    profileDomain: 'https://shop.example',
                    webhookUrlOverride: 'https://agent.example/webhook',
                    agentAllowlist: ['agent.example'],
                )),
                $this->guard(),
                $this->salesChannelViewProvider(),
                $this->orderLoader(),
                $permalinkBuilder,
                $mapper,
                new DeferredOrderWebhookPublisher(static fn () => $publisher, new RequestStack()),
            ),
        );

        $subscriber->onOrderStateChanged(new OrderStateMachineStateChangeEvent(
            'state_enter.'.OrderStates::STATE_MACHINE.'.'.OrderStates::STATE_IN_PROGRESS,
            $order,
            Context::createDefaultContext(),
        ));
    }

    #[Test]
    public function testStateChangeOfNonUcpOrderDoesNotPublishWebhook(): void
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);

        $completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $completionStore->method('completedCheckoutId')->willReturn(null);
        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::never())->method('publish');

        $subscriber = new OrderStateSubscriber(
            $completionStore,
            new OrderWebhookEmitter(
                $this->configService(new UcpConfig()),
                $this->guard(),
                $this->salesChannelViewProvider(),
                $this->orderLoader(),
                new OrderPermalinkBuilder(),
                $this->createMock(ShopwareDataMapperInterface::class),
                new DeferredOrderWebhookPublisher(static fn () => $publisher, new RequestStack()),
            ),
        );

        $subscriber->onOrderStateChanged(new OrderStateMachineStateChangeEvent(
            'state_enter.'.OrderStates::STATE_MACHINE.'.'.OrderStates::STATE_CANCELLED,
            $order,
            Context::createDefaultContext(),
        ));
    }

    /** A sales channel with no domain: the webhook then uses the profile domain from the config. */
    private function salesChannelViewProvider(): SalesChannelViewProvider
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'sales_channel',
            0,
            new SalesChannelCollection(),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));

        return new SalesChannelViewProvider($repository, new StaticSalesChannelTypeResolver());
    }

    /** An order that cannot be read back: the webhook then maps the order the event carried. */
    private function orderLoader(): WebhookOrderLoader
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'order',
            0,
            new OrderCollection(),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));

        return new WebhookOrderLoader($repository);
    }

    private function guard(): CheckoutWebhookUrlGuard
    {
        return new CheckoutWebhookUrlGuard(new SalesChannelViewProvider(
            $this->createMock(EntityRepository::class),
            new StaticSalesChannelTypeResolver(),
        ));
    }

    private function configService(UcpConfig $config): UcpConfigService
    {
        $repository = $this->createMock(UcpConfigRepositoryInterface::class);
        $repository->method('find')->willReturn($config);

        return new UcpConfigService($repository, $this->createMock(LegacyConfigStoreInterface::class));
    }
}
