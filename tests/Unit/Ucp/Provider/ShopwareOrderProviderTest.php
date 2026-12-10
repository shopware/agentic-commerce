<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Provider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\Currency\SalesChannel\AbstractCurrencyRoute;
use Shopware\Core\System\Language\SalesChannel\AbstractLanguageRoute;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Tests\Unit\BuildsUcpRequestContext;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway\Fixtures\StaticSalesChannelContextService;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Gateway\OrderGatewayInterface;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderDeliveryHistory;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderMapper;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Swag\AgenticCommerce\Ucp\Provider\ShopwareOrderProvider;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelLocaleSelector;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Domain\Profile\PlatformProfile;
use Ucp\Sdk\Domain\Security\SignatureVerificationResult;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * @internal
 */
#[CoversClass(ShopwareOrderProvider::class)]
final class ShopwareOrderProviderTest extends TestCase
{
    use BuildsUcpRequestContext;

    private const ORDER_ID = 'order-1';
    private const CHECKOUT_ID = 'checkout-1';
    private const PROFILE_URI = 'https://platform.test/profile.json';

    private ?OrderPlatform $platform;

    /** @var array<string, mixed> */
    private array $session = ['shopwareContextToken' => 'placed-order-token', 'orderId' => self::ORDER_ID];

    private OrderGatewayInterface&MockObject $orderGateway;

    protected function setUp(): void
    {
        $this->platform = new OrderPlatform(hash('sha256', self::PROFILE_URI), null, 'https://shop.test');
        $this->orderGateway = $this->createMock(OrderGatewayInterface::class);
        $this->orderGateway->method('getOrderForSalesChannelContext')->willReturn($this->order());
    }

    #[Test]
    public function testThePlatformThatPlacedTheOrderReadsItWithItsCheckoutAndPermalink(): void
    {
        $this->orderGateway->expects(static::once())->method('getOrderForSalesChannelContext')
            ->with(self::ORDER_ID, static::isInstanceOf(SalesChannelContext::class), $this->session);

        $order = $this->provider()->find(self::ORDER_ID, $this->signedBy(self::PROFILE_URI));

        self::assertNotNull($order);
        self::assertSame(self::ORDER_ID, $order->id);
        self::assertSame(self::CHECKOUT_ID, $order->checkoutId);
        self::assertSame('https://shop.test/account/order/deep-link', $order->permalinkUrl);
        self::assertSame('EUR', $order->currency);
    }

    #[Test]
    public function testAnotherPlatformReadsNothing(): void
    {
        $this->orderGateway->expects(static::never())->method('getOrderForSalesChannelContext');

        self::assertNull($this->provider()->find(self::ORDER_ID, $this->signedBy('https://other-platform.test/profile.json')));
    }

    #[Test]
    public function testAPlatformWhoseSignatureDidNotVerifyReadsNothing(): void
    {
        $context = self::ucpRequestContext()
            ->withAttribute(RequestContext::ATTR_PLATFORM_PROFILE, new PlatformProfile(self::PROFILE_URI, '2026-08-25'))
            ->withAttribute(RequestContext::ATTR_SIGNATURE_RESULT, new SignatureVerificationResult(false));

        self::assertNull($this->provider()->find(self::ORDER_ID, $context));
    }

    #[Test]
    public function testAnUnsignedRequestReadsNothing(): void
    {
        $context = self::ucpRequestContext()->withAttribute(RequestContext::ATTR_PLATFORM_PROFILE, new PlatformProfile(self::PROFILE_URI, '2026-08-25'));

        self::assertNull($this->provider()->find(self::ORDER_ID, $context));
    }

    #[Test]
    public function testAnOrderWithoutARecordedPlatformReadsAsNotFound(): void
    {
        $this->platform = null;

        self::assertNull($this->provider()->find(self::ORDER_ID, $this->signedBy(self::PROFILE_URI)));
    }

    #[Test]
    public function testAnOrderWhoseCheckoutSessionExpiredReadsAsNotFound(): void
    {
        $this->session = [];

        self::assertNull($this->provider()->find(self::ORDER_ID, $this->signedBy(self::PROFILE_URI)));
    }

    #[Test]
    public function testAnOrderTheOrderRouteDoesNotFindReadsAsNotFound(): void
    {
        $this->orderGateway = $this->createMock(OrderGatewayInterface::class);
        $this->orderGateway->method('getOrderForSalesChannelContext')->willThrowException(ResourceNotFoundException::forResource('order', self::ORDER_ID));

        self::assertNull($this->provider()->find(self::ORDER_ID, $this->signedBy(self::PROFILE_URI)));
    }

    private function signedBy(string $profileUri): RequestContext
    {
        return self::ucpRequestContext()
            ->withAttribute(RequestContext::ATTR_PLATFORM_PROFILE, new PlatformProfile($profileUri, '2026-08-25'))
            ->withAttribute(RequestContext::ATTR_SIGNATURE_RESULT, new SignatureVerificationResult(true, 'platform-key'));
    }

    private function provider(): ShopwareOrderProvider
    {
        $completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $completionStore->method('completedCheckoutId')->willReturn(self::CHECKOUT_ID);
        $completionStore->method('orderPlatform')->willReturn($this->platform);

        $sessionPersister = $this->createMock(SalesChannelContextPersister::class);
        $sessionPersister->method('load')->willReturn(['swagAgenticCommerce' => ['ucpCheckout' => $this->session]]);

        return new ShopwareOrderProvider(
            $completionStore,
            new CheckoutSessionStore($sessionPersister),
            $this->contextResolver(),
            $this->orderGateway,
            new ShopwareOrderMapper(),
            new OrderPermalinkBuilder(),
            new ShopwareOrderDeliveryHistory($this->createMock(EntityRepository::class)),
        );
    }

    private function contextResolver(): SalesChannelContextResolver
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId('domain-id');
        $domain->setUrl('https://shop.test');
        $domain->setSalesChannelId('sales-channel-id');
        $domain->setLanguageId('language-id');
        $domain->setCurrencyId('currency-id');
        $domainRepository = $this->createMock(EntityRepository::class);
        $domainRepository->method('search')->willReturn(new EntitySearchResult('sales_channel_domain', 1, new SalesChannelDomainCollection([$domain]), null, new Criteria(), Context::createDefaultContext()));

        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getCurrency')->willReturn($currency);

        return new SalesChannelContextResolver(
            new RequestSalesChannelResolver(new SalesChannelDomainResolver($domainRepository), new RequestStack()),
            new StaticSalesChannelContextService($salesChannelContext),
            $this->createMock(SalesChannelContextPersister::class),
            new SalesChannelLocaleSelector($this->createMock(AbstractLanguageRoute::class), $this->createMock(AbstractCurrencyRoute::class)),
            $this->createMock(AbstractContextSwitchRoute::class),
        );
    }

    private function order(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setDeepLinkCode('deep-link');
        $order->setLineItems(new OrderLineItemCollection());
        $order->setPrice(new CartPrice(10.0, 10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));
        $order->setShippingCosts(new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        return $order;
    }
}
