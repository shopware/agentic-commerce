<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Swag\AgenticCommerce\Tests\Unit\System\SalesChannel\Fixtures\StaticSalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutWebhookUrlGuard;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareDataMapperInterface;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessage;
use Swag\AgenticCommerce\Ucp\Order\WebhookOrderLoader;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Ucp\Sdk\Model\Config\RuntimeConfiguration;
use Ucp\Sdk\Model\Order\OrderView;
use Ucp\Sdk\Model\RequestContext;
use Ucp\Sdk\Model\Webhook\OrderWebhookPayload;
use Ucp\Sdk\Model\Webhook\WebhookDispatchResult;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/** @internal */
#[CoversClass(OrderWebhookEmitter::class)]
final class OrderWebhookEmitterTest extends TestCase
{
    use BuildsOrderWebhookEmitter;

    private const ORDER_ID = '99999999999999999999999999999999';
    private const SALES_CHANNEL_ID = '22222222222222222222222222222222';
    private const CHECKOUT_ID = 'checkout-id';
    private const DEEP_LINK_CODE = 'sQ3-deep-link-code_9';

    #[Test]
    public function testPublishesTheOrderViewWithPermalinkAndRebuiltRequestContext(): void
    {
        $order = $this->order();

        // The webhook carries the same order URL the completion and the read return:
        // Shopware's order page addressed by deep-link code, which is what core's own order
        // mails link to and the one URL that works whether or not the buyer is logged in.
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
                static::callback(static fn (OrderWebhookPayload $payload): bool => 'order.created' === $payload->event
                    && self::ORDER_ID === $payload->orderId
                    && self::ORDER_ID === $payload->payload['order']['id']),
                static::callback(static fn (RequestContext $context): bool => 'shop.example' === $context->host
                    && self::SALES_CHANNEL_ID === $context->runtimeConfiguration?->tenantIdentifier),
            )
            ->willReturn(new WebhookDispatchResult('https://agent.example/webhook', 200, true));

        $configService = $this->configService(new UcpConfig(
            profileDomain: 'https://shop.example',
            webhookUrlOverride: 'https://agent.example/webhook',
            agentAllowlist: ['agent.example'],
        ));
        $emitter = new OrderWebhookEmitter(
            $configService,
            $this->guard(),
            $this->salesChannelViewProvider(),
            $this->orderLoader($order),
            new OrderPermalinkBuilder(),
            $mapper,
            $this->messageBusSendingAtOnce($configService, $publisher),
        );

        $emitter->publish('order.created', $order, self::CHECKOUT_ID, Context::createDefaultContext());
    }

    #[Test]
    public function testWithoutAProfileDomainTheSalesChannelDomainAddressesTheOrder(): void
    {
        $order = $this->order();

        $mapper = $this->createMock(ShopwareDataMapperInterface::class);
        $mapper->expects(static::once())
            ->method('toOrderView')
            ->with($order, 'https://channel.example/account/order/'.self::DEEP_LINK_CODE, self::CHECKOUT_ID)
            ->willReturn(new OrderView(self::ORDER_ID, 'EUR', [], []));

        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::once())
            ->method('publish')
            ->with(
                'https://agent.example/webhook',
                static::anything(),
                static::callback(static fn (RequestContext $context): bool => 'channel.example' === $context->host),
            )
            ->willReturn(new WebhookDispatchResult('https://agent.example/webhook', 200, true));

        $configService = $this->configService(new UcpConfig(
            webhookUrlOverride: 'https://agent.example/webhook',
            agentAllowlist: ['agent.example'],
        ));
        $emitter = new OrderWebhookEmitter(
            $configService,
            $this->guard(),
            $this->salesChannelViewProvider('https://channel.example'),
            $this->orderLoader($order),
            new OrderPermalinkBuilder(),
            $mapper,
            $this->messageBusSendingAtOnce($configService, $publisher),
        );

        $emitter->publish('order.created', $order, self::CHECKOUT_ID, Context::createDefaultContext());
    }

    #[Test]
    public function testTheUcpRequestThatCausedTheWebhookAddressesTheOrder(): void
    {
        $order = $this->order();
        $requestContext = new RequestContext('agent-facing.example', runtimeConfiguration: new RuntimeConfiguration('2026-08-25', 'https://agent-facing.example'));

        $mapper = $this->createMock(ShopwareDataMapperInterface::class);
        $mapper->expects(static::once())
            ->method('toOrderView')
            ->with($order, 'https://agent-facing.example/account/order/'.self::DEEP_LINK_CODE, self::CHECKOUT_ID)
            ->willReturn(new OrderView(self::ORDER_ID, 'EUR', [], []));

        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::once())
            ->method('publish')
            ->with(
                'https://agent.example/webhook',
                static::anything(),
                static::callback(static fn (RequestContext $context): bool => 'agent-facing.example' === $context->host
                    && 'https://agent-facing.example' === $context->runtimeConfiguration?->baseUri),
            )
            ->willReturn(new WebhookDispatchResult('https://agent.example/webhook', 200, true));

        $configService = $this->configService(new UcpConfig(
            webhookUrlOverride: 'https://agent.example/webhook',
            agentAllowlist: ['agent.example'],
        ));
        $emitter = new OrderWebhookEmitter(
            $configService,
            $this->guard(),
            $this->salesChannelViewProvider('https://channel.example'),
            $this->orderLoader($order),
            new OrderPermalinkBuilder(),
            $mapper,
            $this->messageBusSendingAtOnce($configService, $publisher),
        );

        $emitter->publish('order.created', $order, self::CHECKOUT_ID, Context::createDefaultContext(), $requestContext);
    }

    #[Test]
    public function testTheWebhookWaitsInTheMessageQueueInsteadOfBeingSentByItsCaller(): void
    {
        $order = $this->order();
        $orderView = new OrderView(self::ORDER_ID, 'EUR', [], []);
        $mapper = $this->createMock(ShopwareDataMapperInterface::class);
        $mapper->method('toOrderView')->willReturn($orderView);

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects(static::once())
            ->method('dispatch')
            ->with(static::equalTo(new OrderWebhookMessage(
                'https://agent.example/webhook',
                'order.created',
                self::ORDER_ID,
                ['order' => $orderView->toArray()],
                self::SALES_CHANNEL_ID,
                'https://shop.example',
            )))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $emitter = new OrderWebhookEmitter(
            $this->configService(new UcpConfig(
                profileDomain: 'https://shop.example',
                webhookUrlOverride: 'https://agent.example/webhook',
                agentAllowlist: ['agent.example'],
            )),
            $this->guard(),
            $this->salesChannelViewProvider(),
            $this->orderLoader($order),
            new OrderPermalinkBuilder(),
            $mapper,
            $messageBus,
        );

        $emitter->publish('order.created', $order, self::CHECKOUT_ID, Context::createDefaultContext());
    }

    #[Test]
    public function testAWebhookThatCannotBeBuiltIsLoggedAndDoesNotFailItsCaller(): void
    {
        $failure = new \RuntimeException('The order has no currency.');
        $mapper = $this->createMock(ShopwareDataMapperInterface::class);
        $mapper->method('toOrderView')->willThrowException($failure);
        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::never())->method('publish');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())
            ->method('error')
            ->with('Order webhook not sent: it could not be built.', [
                'event' => 'order.created',
                'orderId' => self::ORDER_ID,
                'exception' => $failure,
            ]);

        $configService = $this->configService(new UcpConfig(
            profileDomain: 'https://shop.example',
            webhookUrlOverride: 'https://agent.example/webhook',
            agentAllowlist: ['agent.example'],
        ));
        $emitter = new OrderWebhookEmitter(
            $configService,
            $this->guard(),
            $this->salesChannelViewProvider(),
            $this->orderLoader(),
            new OrderPermalinkBuilder(),
            $mapper,
            $this->messageBusSendingAtOnce($configService, $publisher),
            $logger,
        );

        $emitter->publish('order.created', $this->order(), self::CHECKOUT_ID, Context::createDefaultContext());
    }

    #[Test]
    public function testWithoutAnyDomainNothingIsPublished(): void
    {
        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::never())->method('publish');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('warning');

        $configService = $this->configService(new UcpConfig(
            webhookUrlOverride: 'https://agent.example/webhook',
            agentAllowlist: ['agent.example'],
        ));
        $emitter = new OrderWebhookEmitter(
            $configService,
            $this->guard(),
            $this->salesChannelViewProvider(),
            $this->orderLoader(),
            new OrderPermalinkBuilder(),
            $this->createMock(ShopwareDataMapperInterface::class),
            $this->messageBusSendingAtOnce($configService, $publisher),
            $logger,
        );

        $emitter->publish('order.created', $this->order(), self::CHECKOUT_ID, Context::createDefaultContext());
    }

    #[Test]
    public function testTheOrderIsReloadedBeforeItIsMapped(): void
    {
        // The order the event carries misses associations the view reads, the billing address
        // the buyer's phone number sits on among them.
        $billingAddress = new OrderAddressEntity();
        $billingAddress->setId('33333333333333333333333333333333');
        $billingAddress->setPhoneNumber('+49 100 200');
        $hydrated = $this->order();
        $hydrated->setBillingAddress($billingAddress);

        $mapper = $this->createMock(ShopwareDataMapperInterface::class);
        $mapper->expects(static::once())
            ->method('toOrderView')
            ->with(static::callback(static fn (OrderEntity $order): bool => '+49 100 200' === $order->getBillingAddress()?->getPhoneNumber()))
            ->willReturn(new OrderView(self::ORDER_ID, 'EUR', [], []));

        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->method('publish')->willReturn(new WebhookDispatchResult('https://agent.example/webhook', 200, true));

        $configService = $this->configService(new UcpConfig(
            profileDomain: 'https://shop.example',
            webhookUrlOverride: 'https://agent.example/webhook',
            agentAllowlist: ['agent.example'],
        ));
        $emitter = new OrderWebhookEmitter(
            $configService,
            $this->guard(),
            $this->salesChannelViewProvider(),
            $this->orderLoader($hydrated),
            new OrderPermalinkBuilder(),
            $mapper,
            $this->messageBusSendingAtOnce($configService, $publisher),
        );

        $emitter->publish('order.created', $this->order(), self::CHECKOUT_ID, Context::createDefaultContext());
    }

    #[Test]
    public function testAWebhookUrlOutsideTheAllowlistIsNotPublished(): void
    {
        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::never())->method('publish');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('warning');

        $configService = $this->configService(new UcpConfig(
            profileDomain: 'https://shop.example',
            webhookUrlOverride: 'https://evil.example/webhook',
            agentAllowlist: ['agent.example'],
        ));
        $emitter = new OrderWebhookEmitter(
            $configService,
            $this->guard(),
            $this->salesChannelViewProvider(),
            $this->orderLoader(),
            new OrderPermalinkBuilder(),
            $this->createMock(ShopwareDataMapperInterface::class),
            $this->messageBusSendingAtOnce($configService, $publisher),
            $logger,
        );

        $emitter->publish('order.created', $this->order(), self::CHECKOUT_ID, Context::createDefaultContext());
    }

    #[Test]
    public function testWithoutAWebhookUrlNothingIsPublished(): void
    {
        $mapper = $this->createMock(ShopwareDataMapperInterface::class);
        $mapper->expects(static::never())->method('toOrderView');
        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::never())->method('publish');

        $configService = $this->configService(new UcpConfig(profileDomain: 'https://shop.example'));
        $emitter = new OrderWebhookEmitter(
            $configService,
            $this->guard(),
            $this->salesChannelViewProvider(),
            $this->orderLoader(),
            new OrderPermalinkBuilder(),
            $mapper,
            $this->messageBusSendingAtOnce($configService, $publisher),
        );

        $emitter->publish('order.updated', $this->order(), self::CHECKOUT_ID, Context::createDefaultContext());
    }

    private function guard(): CheckoutWebhookUrlGuard
    {
        return new CheckoutWebhookUrlGuard(new SalesChannelViewProvider(
            $this->createMock(EntityRepository::class),
            new StaticSalesChannelTypeResolver(),
        ));
    }

    private function salesChannelViewProvider(?string $domainUrl = null): SalesChannelViewProvider
    {
        $salesChannels = new SalesChannelCollection();
        if (null !== $domainUrl) {
            $domain = new SalesChannelDomainEntity();
            $domain->setId('44444444444444444444444444444444');
            $domain->setUrl($domainUrl);

            $salesChannel = new SalesChannelEntity();
            $salesChannel->setId(self::SALES_CHANNEL_ID);
            $salesChannel->setDomains(new SalesChannelDomainCollection([$domain]));
            $salesChannels->add($salesChannel);
        }

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'sales_channel',
            $salesChannels->count(),
            $salesChannels,
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));

        return new SalesChannelViewProvider($repository, new StaticSalesChannelTypeResolver());
    }

    private function orderLoader(?OrderEntity $hydrated = null): WebhookOrderLoader
    {
        $orders = new OrderCollection(null !== $hydrated ? [$hydrated] : []);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'order',
            $orders->count(),
            $orders,
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));

        return new WebhookOrderLoader($repository);
    }

    private function order(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setSalesChannelId(self::SALES_CHANNEL_ID);
        $order->setDeepLinkCode(self::DEEP_LINK_CODE);

        return $order;
    }

    private function configService(UcpConfig $config): UcpConfigService
    {
        $repository = $this->createMock(UcpConfigRepositoryInterface::class);
        $repository->method('find')->willReturn($config);

        return new UcpConfigService($repository, $this->createMock(LegacyConfigStoreInterface::class));
    }
}
