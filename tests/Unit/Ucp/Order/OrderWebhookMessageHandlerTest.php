<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Order;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDeliveryPosition\OrderDeliveryPositionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDeliveryPosition\OrderDeliveryPositionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineHistory\StateMachineHistoryCollection;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineHistory\StateMachineHistoryEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigResolver;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderDeliveryHistory;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderMapper;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessage;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessageHandler;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Order\Order;
use Ucp\Sdk\Domain\Webhook\WebhookDispatchResult;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/**
 * @internal
 */
#[CoversClass(OrderWebhookMessageHandler::class)]
final class OrderWebhookMessageHandlerTest extends TestCase
{
    private const ORDER_ID = 'order-1';
    private const SALES_CHANNEL_ID = 'sales-channel-1';

    /** @var array<string, mixed> */
    private array $config = ['active' => true, 'enabledCapabilities' => ['checkout', 'order'], 'enabledTransports' => ['rest']];

    private ?OrderEntity $order;

    private OrderWebhookPublisherInterface&MockObject $publisher;

    private LoggerInterface&MockObject $logger;

    /** @var list<StateMachineHistoryEntity> */
    private array $deliveryHistory = [];

    protected function setUp(): void
    {
        $this->order = $this->order();
        $this->publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    #[Test]
    public function testTheOrderIsSentToTheTargetSignedForTheChannelUnderTheBusinessProfileItWasPlacedWith(): void
    {
        $this->publisher->expects(static::once())->method('publish')
            ->with(
                static::callback(static function (Order $order): bool {
                    self::assertSame(self::ORDER_ID, $order->id);
                    self::assertSame('checkout-1', $order->checkoutId);
                    self::assertSame('https://shop.test/en/account/order/deep-link', $order->permalinkUrl);
                    self::assertSame('EUR', $order->currency);

                    return true;
                }),
                'https://platform.test/webhooks',
                static::callback(static function (RuntimeConfig $config): bool {
                    self::assertSame('https://shop.test/en', $config->protocol->baseUri);
                    self::assertSame(self::SALES_CHANNEL_ID, $config->tenantId);

                    return true;
                }),
            )
            ->willReturn(new WebhookDispatchResult('webhook-id', 'https://platform.test/webhooks', true, 1, 204));
        $this->logger->expects(static::never())->method(static::anything());

        $this->handle();
    }

    #[Test]
    public function testAnUndeliveredWebhookIsLogged(): void
    {
        $this->publisher->method('publish')->willReturn(new WebhookDispatchResult('webhook-id', 'https://platform.test/webhooks', false, 4, 503, 'The receiver answered HTTP 503.'));
        $this->logger->expects(static::once())->method('warning')->with('The order webhook was not delivered.', static::callback(static fn (array $context): bool => 503 === $context['status']));

        $this->handle();
    }

    #[Test]
    public function testAFailureIsLoggedAndNotThrownSoTheQueueDoesNotSendItAgain(): void
    {
        $this->publisher->method('publish')->willThrowException(new \RuntimeException('No active signing key is stored.'));
        $this->logger->expects(static::once())->method('error')->with('Sending the order webhook failed.');

        $this->handle();
    }

    #[Test]
    public function testAChannelThatServesNoUcpAnymoreSendsNothing(): void
    {
        $this->config = ['active' => false];
        $this->publisher->expects(static::never())->method('publish');

        $this->handle();
    }

    #[Test]
    public function testTheWebhookCarriesTheShipmentOfAShippedDelivery(): void
    {
        $line = new OrderLineItemEntity();
        $line->setId('line-a');
        $line->setIdentifier('product-a');
        $line->setLabel('Product A');
        $line->setQuantity(2);
        $line->setPrice(new CalculatedPrice(5.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), 2));
        $this->order?->setLineItems(new OrderLineItemCollection([$line]));
        $shipped = new StateMachineStateEntity();
        $shipped->setTechnicalName('shipped');
        $position = new OrderDeliveryPositionEntity();
        $position->setId('position-a');
        $position->setOrderLineItemId('line-a');
        $position->setQuantity(2);
        $method = new ShippingMethodEntity();
        $method->setId('method-1');
        $method->setTrackingUrl('https://carrier.example/track/%s');
        $delivery = new OrderDeliveryEntity();
        $delivery->setId('delivery-1');
        $delivery->setStateMachineState($shipped);
        $delivery->setPositions(new OrderDeliveryPositionCollection([$position]));
        $delivery->setShippingMethod($method);
        $delivery->setTrackingCodes(['TRACK1']);
        $this->order?->setDeliveries(new OrderDeliveryCollection([$delivery]));
        $entry = new StateMachineHistoryEntity();
        $entry->setId('history-1');
        $entry->setReferencedId('delivery-1');
        $entry->setCreatedAt(new \DateTimeImmutable('2026-12-06T09:30:00+00:00'));
        $this->deliveryHistory = [$entry];

        $this->publisher->expects(static::once())->method('publish')
            ->with(
                static::callback(static function (Order $order): bool {
                    self::assertSame(2, $order->lineItems[0]->quantity->fulfilled);
                    self::assertCount(1, $order->events);
                    self::assertSame('2026-12-06T09:30:00+00:00', $order->events[0]->occurredAt);
                    self::assertSame('https://carrier.example/track/TRACK1', $order->events[0]->trackingUrl);

                    return true;
                }),
                static::anything(),
                static::anything(),
            )
            ->willReturn(new WebhookDispatchResult('webhook-id', 'https://platform.test/webhooks', true, 1, 204));

        $this->handle();
    }

    #[Test]
    public function testADeletedOrderSendsNothing(): void
    {
        $this->order = null;
        $this->publisher->expects(static::never())->method('publish');

        $this->handle();
    }

    private function handle(): void
    {
        $orderRepository = $this->createMock(EntityRepository::class);
        $orderRepository->method('search')->willReturnCallback(
            fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult('order', null === $this->order ? 0 : 1, new OrderCollection(null === $this->order ? [] : [$this->order]), null, $criteria, $context),
        );
        $completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $completionStore->method('completedCheckoutId')->willReturn('checkout-1');
        $configRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $configRepository->method('find')->willReturn(UcpConfig::fromArray($this->config));
        $configService = new UcpConfigService($configRepository, $this->createMock(LegacyConfigStoreInterface::class));
        $historyRepository = $this->createMock(EntityRepository::class);
        $historyRepository->method('search')->willReturnCallback(
            fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult('state_machine_history', \count($this->deliveryHistory), new StateMachineHistoryCollection($this->deliveryHistory), null, $criteria, $context),
        );

        $handler = new OrderWebhookMessageHandler(
            $orderRepository,
            $completionStore,
            $configService,
            new ShopwareRuntimeConfigResolver(
                RuntimeConfig::builder('https://bundle.example')->build(),
                new RequestSalesChannelResolver(new SalesChannelDomainResolver($this->createMock(EntityRepository::class)), new RequestStack()),
                $configService,
                new ShopwareVersionDetector('6.7.0.0'),
            ),
            new ShopwareOrderMapper(),
            new OrderPermalinkBuilder(),
            $this->publisher,
            new ShopwareOrderDeliveryHistory($historyRepository),
            $this->logger,
        );

        $handler(new OrderWebhookMessage(self::ORDER_ID, self::SALES_CHANNEL_ID, 'https://platform.test/webhooks', 'https://shop.test/en'));
    }

    private function order(): OrderEntity
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setDeepLinkCode('deep-link');
        $order->setCurrency($currency);
        $order->setLineItems(new OrderLineItemCollection());
        $order->setPrice(new CartPrice(10.0, 10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));
        $order->setShippingCosts(new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        return $order;
    }
}
