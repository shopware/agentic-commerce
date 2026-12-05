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
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Currency\CurrencyEntity;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigResolver;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderMapper;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessage;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessageHandler;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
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

        $handler = new OrderWebhookMessageHandler(
            $orderRepository,
            $completionStore,
            $configService,
            new ShopwareRuntimeConfigResolver(
                RuntimeConfig::builder('https://bundle.example')->build(),
                new SalesChannelDomainResolver($this->createMock(EntityRepository::class)),
                $configService,
                new ShopwareVersionDetector('6.7.0.0'),
            ),
            new ShopwareOrderMapper(),
            new OrderPermalinkBuilder(),
            $this->publisher,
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
