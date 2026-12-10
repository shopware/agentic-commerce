<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryDate;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPosition;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPositionCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingCost;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingCostCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartLoadRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractShippingCostRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\ShippingCostRouteResponse;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductListRoute;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\Currency\SalesChannel\AbstractCurrencyRoute;
use Shopware\Core\System\Language\SalesChannel\AbstractLanguageRoute;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\AgenticCommerce\AgenticFiles\SalesChannelBaseUrlResolver;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\System\SalesChannel\AbstractSalesChannelTypeResolver;
use Swag\AgenticCommerce\Tests\Unit\BuildsAdvertisedPaymentHandlers;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway\Fixtures\RecordingCartDeleteRoute;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway\Fixtures\RecordingCartItemAddRoute;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway\Fixtures\RecordingCartItemRemoveRoute;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway\Fixtures\RecordingCartItemUpdateRoute;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway\Fixtures\RecordingCartLoadRoute;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway\Fixtures\StaticSalesChannelContextService;
use Swag\AgenticCommerce\Ucp\Cart\CartSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompleter;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutContinueUrlBuilderInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutGuestAddressPayloadResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutLegalLinkBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AbstractCompletionPaymentApplier;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CheckoutPaymentSelector;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentGate;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentProcessor;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\PlacedOrderPaymentMethodGate;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Customer\GuestCustomerContextProvisionerInterface;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedAuthToken;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedSessionOffer;
use Swag\AgenticCommerce\Ucp\Gateway\OrderGatewayInterface;
use Swag\AgenticCommerce\Ucp\Gateway\OrderPaymentGatewayInterface;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCartGateway;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCartMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCheckoutGateway;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCheckoutMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareFulfillmentMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareShippingOptions;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Swag\AgenticCommerce\Ucp\Payment\SalesChannelPaymentMethods;
use Swag\AgenticCommerce\Ucp\SalesChannel\ContextTokenGenerator;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelLocaleSelector;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\RouterInterface;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Checkout\CheckoutCompleteCommand;
use Ucp\Sdk\Domain\Checkout\CheckoutCreateCommand;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Checkout\CheckoutUpdateCommand;
use Ucp\Sdk\Domain\Checkout\Payment;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Domain\Common\Buyer;
use Ucp\Sdk\Domain\Common\Item;
use Ucp\Sdk\Domain\Common\JsonObject;
use Ucp\Sdk\Domain\Common\LineItem as UcpLineItem;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Domain\Profile\PlatformProfile;
use Ucp\Sdk\Domain\Profile\ProfileEntity;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Error\BusinessOutcomeException;
use Ucp\Sdk\Error\MessageSeverity;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
#[CoversClass(ShopwareCheckoutGateway::class)]
final class ShopwareCheckoutGatewayTest extends TestCase
{
    use BuildsAdvertisedPaymentHandlers;

    private const ORDER_ID = '00000000000000000000000000000001';

    private const DESTINATION = [
        'street_address' => '1 Test Street',
        'address_locality' => 'London',
        'postal_code' => 'SW1A 1AA',
        'address_country' => 'GB',
    ];

    /**
     * @var array<string, array<string, mixed>> the payload per context token, as the persister keeps it
     */
    private array $persisted = [];

    private Cart $cart;

    private RecordingCartDeleteRoute $deleteRoute;

    /**
     * @var list<string> the shipping methods the context was switched to
     */
    private array $switchedShippingMethods = [];

    private ShopwareCheckoutGateway $gateway;

    private bool $lockAcquirable = true;

    private OrderGatewayInterface&MockObject $orderGateway;

    private CheckoutCompletionStoreInterface&MockObject $completionStore;

    private AbstractCompletionPaymentApplier&MockObject $applier;

    private OrderPaymentGatewayInterface&MockObject $paymentGateway;

    protected function setUp(): void
    {
        $this->persisted = [];
        $this->switchedShippingMethods = [];
        $this->lockAcquirable = true;
        $this->cart = new Cart('cart-token');
        $this->deleteRoute = new RecordingCartDeleteRoute();
        $this->orderGateway = $this->createMock(OrderGatewayInterface::class);
        $this->completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $this->applier = $this->createMock(AbstractCompletionPaymentApplier::class);
        $this->paymentGateway = $this->createMock(OrderPaymentGatewayInterface::class);
        $this->gateway = $this->buildGateway();
    }

    #[Test]
    public function testACheckoutCreatedFromLineItemsIsIncompleteUntilItHasABuyerAndAnAddress(): void
    {
        $checkout = $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 2)]), self::requestContext());

        self::assertSame('cart-token', $checkout->id);
        self::assertSame(CheckoutStatus::Incomplete, $checkout->status);
        self::assertSame(['$.buyer.email', '$.fulfillment.methods[0].destinations'], array_map(static fn (Message $message): ?string => $message->path, $checkout->messages));
        self::assertCount(1, $checkout->lineItems);
        self::assertSame(2, $checkout->lineItems[0]->quantity);
    }

    #[Test]
    public function testTheSessionRemembersThePlatformThatCreatedTheCheckout(): void
    {
        $platformProfile = new PlatformProfile('https://platform.test/profile.json', '2026-08-25', capabilities: [
            'dev.ucp.shopping.order' => [new ProfileEntity('dev.ucp.shopping.order', '2026-08-25', config: new JsonObject(['webhook_url' => 'https://platform.test/webhooks']))],
        ]);

        $this->gateway->create(
            new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]),
            self::requestContext()->withAttribute(RequestContext::ATTR_PLATFORM_PROFILE, $platformProfile),
        );

        $sessionStore = new CheckoutSessionStore($this->createMock(SalesChannelContextPersister::class));
        self::assertEquals(
            new OrderPlatform(hash('sha256', 'https://platform.test/profile.json'), 'https://platform.test/webhooks', 'https://shop.test'),
            $sessionStore->platform($this->persisted['cart-token']['swagAgenticCommerce']['ucpCheckout']),
        );
    }

    #[Test]
    public function testAnUpdateFromAnotherPlatformKeepsThePlatformThatCreatedTheCheckout(): void
    {
        $creator = new PlatformProfile('https://platform.test/profile.json', '2026-08-25');
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext()->withAttribute(RequestContext::ATTR_PLATFORM_PROFILE, $creator));

        $this->gateway->update(
            new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 2)]),
            self::requestContext()->withAttribute(RequestContext::ATTR_PLATFORM_PROFILE, new PlatformProfile('https://other-platform.test/profile.json', '2026-08-25')),
        );

        $sessionStore = new CheckoutSessionStore($this->createMock(SalesChannelContextPersister::class));
        self::assertSame(
            hash('sha256', 'https://platform.test/profile.json'),
            $sessionStore->platform($this->persisted['cart-token']['swagAgenticCommerce']['ucpCheckout'])?->scope,
        );
    }

    #[Test]
    public function testAnOpenCheckoutOnAChannelThatServesTheEmbeddedPageContinuesThereInsteadOfOnTheMerchantUrl(): void
    {
        $checkout = $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::embeddedRequestContext());

        self::assertSame([], $checkout->embedded?->delegate);
        self::assertStringStartsWith('https://shop.test/ucp/embedded/checkout/cart-token?ec_auth=v1.', (string) $checkout->continueUrl);
    }

    #[Test]
    public function testACheckoutOnAChannelWithoutTheEmbeddedTransportIsRedirectOnlyAndContinuesOnTheMerchantUrl(): void
    {
        $checkout = $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());

        self::assertNull($checkout->embedded);
        self::assertSame('https://shop.test/checkout/cart-token', $checkout->continueUrl);
    }

    #[Test]
    public function testACanceledCheckoutIsNotOfferedForEmbedding(): void
    {
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::embeddedRequestContext());

        $canceled = $this->gateway->cancel('cart-token', self::embeddedRequestContext());

        self::assertSame(CheckoutStatus::Canceled, $canceled->status);
        self::assertNull($canceled->embedded);
    }

    #[Test]
    public function testACheckoutWithABuyerAndAShippingDestinationIsReadyForCompletion(): void
    {
        $command = new CheckoutCreateCommand(
            [$this->ucpLineItem('product-a', 1)],
            buyer: new Buyer('Ada', 'Lovelace', 'ada@example.com'),
            extensions: ['fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [self::DESTINATION]]]]],
        );

        $checkout = $this->gateway->create($command, self::requestContext());

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertSame('ada@example.com', $checkout->buyer?->email);
    }

    #[Test]
    public function testACheckoutCreatedFromACartKeepsTheCartsIdAndContents(): void
    {
        $this->cart->add($this->productLineItem('line-a', 'product-a', 3));
        $this->persisted['cart-token'] = ['swagAgenticCommerce' => ['ucpCart' => ['registered' => true]]];

        $checkout = $this->gateway->create(new CheckoutCreateCommand(cartId: 'cart-token', buyer: new Buyer(email: 'ada@example.com')), self::requestContext());

        self::assertSame('cart-token', $checkout->id);
        self::assertSame(3, $checkout->lineItems[0]->quantity);
    }

    #[Test]
    public function testALineItemOfTheRequestIsIgnoredWhenTheCheckoutIsCreatedFromACart(): void
    {
        $this->cart->add($this->productLineItem('line-a', 'product-a', 1));
        $this->persisted['cart-token'] = ['swagAgenticCommerce' => ['ucpCart' => ['registered' => true]]];

        $checkout = $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-b', 5)], 'cart-token'), self::requestContext());

        self::assertSame(['product-a'], array_map(static fn (UcpLineItem $lineItem): string => $lineItem->item->id, $checkout->lineItems));
    }

    #[Test]
    public function testConvertingACartAgainAnswersWithTheOpenCheckoutInsteadOfOverwritingIt(): void
    {
        $this->cart->add($this->productLineItem('line-a', 'product-a', 1));
        $this->persisted['cart-token'] = ['swagAgenticCommerce' => ['ucpCart' => ['registered' => true]]];
        $this->gateway->create(new CheckoutCreateCommand(cartId: 'cart-token', buyer: new Buyer(email: 'ada@example.com')), self::requestContext());

        $repeated = $this->gateway->create(new CheckoutCreateCommand(cartId: 'cart-token', buyer: new Buyer(email: 'grace@example.com')), self::requestContext());

        self::assertSame('cart-token', $repeated->id);
        self::assertSame('ada@example.com', $repeated->buyer?->email);
    }

    #[Test]
    public function testConvertingACartWhoseCheckoutIsCompletedAnswersTheCompletedCheckout(): void
    {
        $this->cart->add($this->productLineItem('line-a', 'product-a', 1));
        $this->persisted['cart-token'] = ['swagAgenticCommerce' => ['ucpCart' => ['registered' => true]]];
        $this->placeOrderForCheckout();

        $checkout = $this->gateway->create(new CheckoutCreateCommand(cartId: 'cart-token'), self::requestContext());

        self::assertSame(CheckoutStatus::Completed, $checkout->status);
        self::assertSame(self::ORDER_ID, $checkout->order['id'] ?? null);
    }

    #[Test]
    public function testConvertingACartReadsTheCheckoutUnderTheTokenItWasMovedTo(): void
    {
        $this->cart->add($this->productLineItem('line-a', 'product-a', 1));
        $this->persisted['cart-token'] = ['swagAgenticCommerce' => ['ucpCart' => ['registered' => true]]];
        $this->createReadyCheckout();
        $this->persisted['cart-token']['swagAgenticCommerce']['ucpCheckout']['shopwareContextToken'] = 'rotated-token';
        $this->persisted['rotated-token'] = ['swagAgenticCommerce' => ['ucpCheckout' => $this->persisted['cart-token']['swagAgenticCommerce']['ucpCheckout']]];

        $checkout = $this->gateway->create(new CheckoutCreateCommand(cartId: 'cart-token'), self::requestContext());

        self::assertSame('cart-token', $checkout->id);
        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertSame(1, $checkout->lineItems[0]->quantity);
    }

    #[Test]
    public function testACartIdNoCartWasCreatedUnderIsNotFound(): void
    {
        $this->expectException(ResourceNotFoundException::class);

        $this->gateway->create(new CheckoutCreateCommand(cartId: 'cart-token'), self::requestContext());
    }

    #[Test]
    public function testAnUnknownCheckoutIsNotFound(): void
    {
        $this->expectException(ResourceNotFoundException::class);

        $this->gateway->get('cart-token', self::requestContext());
    }

    #[Test]
    public function testGetReturnsTheBuyerAndTheStatusOfTheStoredSession(): void
    {
        $this->gateway->create(new CheckoutCreateCommand(
            [$this->ucpLineItem('product-a', 1)],
            buyer: new Buyer('Ada', 'Lovelace', 'ada@example.com', '+49 1234'),
            extensions: ['fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [self::DESTINATION]]]]],
        ), self::requestContext());

        $checkout = $this->gateway->get('cart-token', self::requestContext());

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertEquals(new Buyer('Ada', 'Lovelace', 'ada@example.com', '+49 1234'), $checkout->buyer);
    }

    #[Test]
    public function testAnUpdateReplacesTheBuyerAndKeepsTheStoredAddress(): void
    {
        $this->gateway->create(new CheckoutCreateCommand(
            [$this->ucpLineItem('product-a', 1)],
            buyer: new Buyer(email: 'ada@example.com'),
            extensions: ['fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [self::DESTINATION]]]]],
        ), self::requestContext());

        $withoutBuyer = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)]), self::requestContext());
        $withNewBuyer = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], new Buyer(email: 'grace@example.com')), self::requestContext());

        self::assertNull($withoutBuyer->buyer);
        self::assertSame(CheckoutStatus::Incomplete, $withoutBuyer->status);
        self::assertSame('grace@example.com', $withNewBuyer->buyer?->email);
        self::assertSame(CheckoutStatus::ReadyForComplete, $withNewBuyer->status);
    }

    #[Test]
    public function testAnUpdateAppliesTheLineItemsOfTheRequest(): void
    {
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 4)]), self::requestContext());

        self::assertSame(4, $checkout->lineItems[0]->quantity);
    }

    #[Test]
    public function testAnUpdateReportsTheDiscountCodesItCarried(): void
    {
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], discountCodes: ['SUMMER10']), self::requestContext());

        self::assertSame(['SUMMER10'], $checkout->discounts?->codes);
    }

    #[Test]
    public function testAnUpdateOfAnUnknownCheckoutIsNotFound(): void
    {
        $this->expectException(ResourceNotFoundException::class);

        $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)]), self::requestContext());
    }

    #[Test]
    public function testCancelEmptiesTheCartAndTheCheckoutStaysCanceled(): void
    {
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());

        $canceled = $this->gateway->cancel('cart-token', self::requestContext());
        $read = $this->gateway->get('cart-token', self::requestContext());

        self::assertSame(1, $this->deleteRoute->deleteCalls);
        self::assertSame(CheckoutStatus::Canceled, $canceled->status);
        self::assertSame(CheckoutStatus::Canceled, $read->status);
    }

    #[Test]
    public function testACanceledCheckoutCannotBeCanceledAgain(): void
    {
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());
        $this->gateway->cancel('cart-token', self::requestContext());

        $this->expectException(BusinessOutcomeException::class);
        $this->expectExceptionMessage('canceled already');

        $this->gateway->cancel('cart-token', self::requestContext());
    }

    #[Test]
    public function testACanceledCheckoutCannotBeUpdated(): void
    {
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());
        $this->gateway->cancel('cart-token', self::requestContext());

        $this->expectException(BusinessOutcomeException::class);
        $this->expectExceptionMessage('Canceled checkout sessions cannot be updated.');

        $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)]), self::requestContext());
    }

    #[Test]
    public function testACheckoutThatIsNotReadyAnswersAsItStandsWithWhatIsMissingAndPlacesNoOrder(): void
    {
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());
        $this->orderGateway->expects(static::never())->method('placeOrder');

        $checkout = $this->gateway->complete(new CheckoutCompleteCommand('cart-token', new Payment([$this->invoiceInstrument()])), self::requestContext());

        self::assertSame(CheckoutStatus::Incomplete, $checkout->status);
        self::assertSame(['field_required', 'field_required'], array_map(static fn (Message $message): ?string => $message->code, $checkout->messages));
    }

    #[Test]
    public function testAnInstrumentNamingAHandlerTheProfileDoesNotAdvertiseIsRefusedAndTheCheckoutStaysReady(): void
    {
        $this->createReadyCheckout();
        $this->orderGateway->expects(static::never())->method('placeOrder');

        $checkout = $this->gateway->complete(new CheckoutCompleteCommand('cart-token', new Payment([new PaymentInstrument('instrument-1', 'com.example.unadvertised', 'card')])), self::requestContext());

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertSame(['payment_failed'], array_map(static fn (Message $message): ?string => $message->code, $checkout->messages));
        self::assertSame('$.payment.instruments[0].handler_id', $checkout->messages[0]->path);
    }

    #[Test]
    public function testACompletionWithoutAnInstrumentIsRefusedAsPaymentFailed(): void
    {
        $this->createReadyCheckout();
        $this->orderGateway->expects(static::never())->method('placeOrder');

        $checkout = $this->gateway->complete(new CheckoutCompleteCommand('cart-token', new Payment()), self::requestContext());

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertSame('payment_failed', $checkout->messages[0]->code);
        self::assertSame(MessageSeverity::Recoverable, $checkout->messages[0]->severity);
        self::assertSame('$.payment.instruments', $checkout->messages[0]->path);
    }

    #[Test]
    public function testACheckoutThatACompletionIsRunningForIsBusyRatherThanMissing(): void
    {
        $this->lockAcquirable = false;
        $this->gateway = $this->buildGateway();

        $this->expectException(UcpProtocolException::class);
        $this->expectExceptionMessage('Checkout completion is already processing');

        $this->gateway->get('cart-token', self::requestContext());
    }

    #[Test]
    public function testAnUpdateWithAnInstrumentTheProfileDoesNotAdvertiseKeepsTheCheckoutAndAddsThePaymentRefusal(): void
    {
        $this->createReadyCheckout();

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], new Buyer(email: 'ada@example.com'), payment: new Payment([new PaymentInstrument('instrument-1', 'com.example.unadvertised', 'card')]), extensions: ['fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [self::DESTINATION]]]]]), self::requestContext());

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertSame(['payment_failed'], array_map(static fn (Message $message): ?string => $message->code, $checkout->messages));
    }

    #[Test]
    public function testAnUpdateWithAnAdvertisedInstrumentFollowsTheTotalsOfItsPaymentMethod(): void
    {
        $this->createReadyCheckout();
        $this->applier->expects(static::once())->method('apply')->willReturnArgument(1);

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], new Buyer(email: 'ada@example.com'), payment: new Payment([$this->invoiceInstrument()]), extensions: ['fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [self::DESTINATION]]]]]), self::requestContext());

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertSame([], $checkout->messages);
    }

    #[Test]
    public function testACompletedCheckoutIsReadFromItsOrder(): void
    {
        $this->placeOrderForCheckout();

        $checkout = $this->gateway->get('cart-token', self::requestContext());

        self::assertSame(CheckoutStatus::Completed, $checkout->status);
        self::assertSame(['id' => self::ORDER_ID, 'permalink_url' => 'https://shop.test/account/order/deep-link-code'], $checkout->order);
        self::assertSame('ada@example.com', $checkout->buyer?->email);
    }

    #[Test]
    public function testCompletingACompletedCheckoutAnswersWithItsOrderAndPaysNothing(): void
    {
        $this->placeOrderForCheckout();
        $this->orderGateway->expects(static::never())->method('placeOrder');

        $checkout = $this->gateway->complete(new CheckoutCompleteCommand('cart-token', new Payment([$this->invoiceInstrument()])), self::requestContext());

        self::assertSame(CheckoutStatus::Completed, $checkout->status);
        self::assertSame(self::ORDER_ID, $checkout->order['id'] ?? null);
    }

    #[Test]
    public function testACompletedCheckoutCannotBeUpdated(): void
    {
        $this->placeOrderForCheckout();

        $this->expectException(BusinessOutcomeException::class);
        $this->expectExceptionMessage('Completed checkout sessions cannot be updated.');

        $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 2)]), self::requestContext());
    }

    #[Test]
    public function testUpdatingAnOrderTheBuyerIsStillPayingAnswersTheUnchangedCheckoutWithARecoverableError(): void
    {
        $this->placeOrderForCheckout(OrderTransactionStates::STATE_OPEN);
        $this->persisted['cart-token']['swagAgenticCommerce']['ucpCheckout']['status'] = 'complete_in_progress';
        $this->persisted['cart-token']['swagAgenticCommerce']['ucpCheckout'][CompletionPaymentResult::SESSION_BUYER_PAYS_KEY] = true;

        $this->orderGateway->expects(static::never())->method('placeOrder');

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 2)]), self::requestContext());

        self::assertSame(CheckoutStatus::CompleteInProgress, $checkout->status);
        self::assertCount(1, $checkout->messages);
        self::assertSame('payment_in_progress', $checkout->messages[0]->code);
        self::assertSame(MessageSeverity::Recoverable, $checkout->messages[0]->severity);
        self::assertSame('The buyer is still paying the order. The checkout can be updated once that payment fails.', $checkout->messages[0]->content);
    }

    #[Test]
    public function testACheckoutWithAPlacedOrderCannotBeCanceled(): void
    {
        $this->placeOrderForCheckout();

        $this->expectException(BusinessOutcomeException::class);
        $this->expectExceptionMessage('Checkout sessions with a placed order cannot be canceled.');

        $this->gateway->cancel('cart-token', self::requestContext());
    }

    #[Test]
    public function testACheckoutWhosePaymentFailedIsPaidAgainWithTheInstrumentOfAnotherCompletion(): void
    {
        $this->placeOrderForCheckout(OrderTransactionStates::STATE_FAILED);
        $this->paymentGateway->expects(static::once())->method('pay')->willReturn(null);

        $checkout = $this->gateway->complete(new CheckoutCompleteCommand('cart-token', new Payment([$this->invoiceInstrument()])), self::requestContext());

        self::assertSame(CheckoutStatus::Completed, $checkout->status);
    }

    #[Test]
    public function testAFailedPaymentIsNotPaidAgainWithAnInstrumentTheProfileDoesNotAdvertise(): void
    {
        $this->placeOrderForCheckout(OrderTransactionStates::STATE_FAILED);
        $this->paymentGateway->expects(static::never())->method('pay');

        $checkout = $this->gateway->complete(new CheckoutCompleteCommand('cart-token', new Payment([new PaymentInstrument('instrument-1', 'com.example.unadvertised', 'card')])), self::requestContext());

        self::assertSame(CheckoutStatus::Incomplete, $checkout->status);
        self::assertSame(['payment_failed'], array_map(static fn (Message $message): ?string => $message->code, $checkout->messages));
        self::assertSame('$.payment.instruments[0].handler_id', $checkout->messages[0]->path);
    }

    #[Test]
    public function testAnUpdateOfACheckoutWhosePaymentFailedMarksItReadyToPayAgain(): void
    {
        $this->placeOrderForCheckout(OrderTransactionStates::STATE_FAILED);

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [], payment: new Payment([$this->invoiceInstrument()])), self::requestContext());

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
    }

    #[Test]
    public function testAnUpdateOfACheckoutWhosePaymentFailedRefusesOtherLineItems(): void
    {
        $this->placeOrderForCheckout(OrderTransactionStates::STATE_FAILED);

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 9)], payment: new Payment([$this->invoiceInstrument()])), self::requestContext());

        self::assertSame(['order_placed'], array_map(static fn (Message $message): ?string => $message->code, $checkout->messages));
    }

    #[Test]
    public function testACanceledCheckoutCannotBeCompleted(): void
    {
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());
        $this->gateway->cancel('cart-token', self::requestContext());

        $this->expectException(BusinessOutcomeException::class);

        $this->gateway->complete(new CheckoutCompleteCommand('cart-token', new Payment()), self::requestContext());
    }

    #[Test]
    public function testTheCheckoutReportsTheShippingAddressAndTheShippingMethodsAsFulfillment(): void
    {
        self::requireShippingCostRoute();
        $this->deliverProductA();

        $checkout = $this->gateway->create(new CheckoutCreateCommand(
            [$this->ucpLineItem('product-a', 1)],
            extensions: ['fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [['id' => 'dest_home'] + self::DESTINATION]]]]],
        ), self::requestContext());
        $read = $this->gateway->get('cart-token', self::requestContext());

        foreach ([$checkout, $read] as $reported) {
            $method = $reported->extensions['fulfillment']['methods'][0];
            self::assertSame(['product-a'], $method['line_item_ids']);
            self::assertSame('dest_home', $method['selected_destination_id']);
            self::assertSame('dest_home', $method['destinations'][0]['id']);
            self::assertSame('standard', $method['groups'][0]['selected_option_id']);
            self::assertSame(['standard', 'express'], array_column($method['groups'][0]['options'], 'id'));
        }
    }

    #[Test]
    public function testAnUpdateSelectingAnOfferedOptionSwitchesTheShippingMethod(): void
    {
        self::requireShippingCostRoute();
        $this->deliverProductA();
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());

        $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], extensions: [
            'fulfillment' => ['methods' => [['id' => 'shipping', 'line_item_ids' => ['product-a'], 'groups' => [['id' => 'shipping', 'selected_option_id' => 'express']]]]],
        ]), self::requestContext());

        self::assertSame(['express'], $this->switchedShippingMethods);
    }

    #[Test]
    public function testAnUpdateWithAnUnknownDestinationLeavesTheCheckoutUnchanged(): void
    {
        $this->deliverProductA();
        $this->gateway->create(new CheckoutCreateCommand(
            [$this->ucpLineItem('product-a', 1)],
            buyer: new Buyer(email: 'ada@example.com'),
            extensions: ['fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [['id' => 'dest_home'] + self::DESTINATION]]]]],
        ), self::requestContext());

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], new Buyer(email: 'grace@example.com'), extensions: [
            'fulfillment' => ['methods' => [['id' => 'shipping', 'line_item_ids' => ['product-a'], 'selected_destination_id' => 'dest_elsewhere']]],
        ]), self::requestContext());

        self::assertSame(CheckoutStatus::Incomplete, $checkout->status);
        self::assertSame('ada@example.com', $checkout->buyer?->email);
        self::assertSame('ada@example.com', $this->gateway->get('cart-token', self::requestContext())->buyer?->email);
        self::assertSame('dest_home', $checkout->extensions['fulfillment']['methods'][0]['selected_destination_id']);
        self::assertSame(['$.fulfillment.methods[0].selected_destination_id'], array_map(static fn (Message $message): ?string => $message->path, $checkout->messages));
        self::assertSame(MessageSeverity::Recoverable, $checkout->messages[0]->severity);
    }

    #[Test]
    public function testAnUpdateWithAnOptionTheCheckoutDoesNotOfferSwitchesNothing(): void
    {
        $this->deliverProductA();
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], extensions: [
            'fulfillment' => ['methods' => [['id' => 'shipping', 'line_item_ids' => ['product-a'], 'groups' => [['id' => 'shipping', 'selected_option_id' => 'drone']]]]],
        ]), self::requestContext());

        self::assertSame([], $this->switchedShippingMethods);
        self::assertContains('$.fulfillment.methods[0].groups[0].selected_option_id', array_map(static fn (Message $message): ?string => $message->path, $checkout->messages));
    }

    #[Test]
    public function testAnUpdateSelectingTheCurrentDestinationKeepsItAlthoughItSendsANewOne(): void
    {
        $this->deliverProductA();
        $this->gateway->create(new CheckoutCreateCommand(
            [$this->ucpLineItem('product-a', 1)],
            extensions: ['fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [['id' => 'dest_home'] + self::DESTINATION]]]]],
        ), self::requestContext());

        $checkout = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], extensions: [
            'fulfillment' => ['methods' => [[
                'id' => 'shipping',
                'line_item_ids' => ['product-a'],
                'selected_destination_id' => 'dest_home',
                'destinations' => [['id' => 'dest_new', 'street_address' => '9 New Road'] + self::DESTINATION],
            ]]],
        ]), self::requestContext());

        foreach ([$checkout, $this->gateway->get('cart-token', self::requestContext())] as $reported) {
            $method = $reported->extensions['fulfillment']['methods'][0];
            self::assertSame('dest_home', $method['selected_destination_id']);
            self::assertSame([['dest_home', '1 Test Street']], array_map(static fn (array $destination): array => [$destination['id'], $destination['street_address']], $method['destinations']));
        }
    }

    #[Test]
    public function testAnUpdateWithAMalformedAddressSwitchesNoShippingMethod(): void
    {
        self::requireShippingCostRoute();
        $this->deliverProductA();
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());

        try {
            $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], extensions: [
                'fulfillment' => ['methods' => [[
                    'id' => 'shipping',
                    'line_item_ids' => ['product-a'],
                    'destinations' => [['postal_code' => '10115']],
                    'groups' => [['id' => 'shipping', 'selected_option_id' => 'express']],
                ]]],
            ]), self::requestContext());
            self::fail('A destination with only a postal code is refused.');
        } catch (UcpProtocolException) {
        }

        self::assertSame([], $this->switchedShippingMethods);
    }

    #[Test]
    public function testAnAddressWithoutACountryReplacesTheOneBeforeAsAWhole(): void
    {
        $this->deliverProductA();
        $this->gateway->create(new CheckoutCreateCommand([$this->ucpLineItem('product-a', 1)]), self::requestContext());
        $withoutCountry = array_diff_key(self::DESTINATION, ['address_country' => true]);

        $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], extensions: [
            'fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [self::DESTINATION]]]],
        ]), self::requestContext());
        $updated = $this->gateway->update(new CheckoutUpdateCommand('cart-token', [$this->ucpLineItem('product-a', 1)], extensions: [
            'fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [$withoutCountry]]]],
        ]), self::requestContext());
        $read = $this->gateway->get('cart-token', self::requestContext());

        $updatedDestination = $updated->extensions['fulfillment']['methods'][0]['destinations'][0];
        $readDestination = $read->extensions['fulfillment']['methods'][0]['destinations'][0];
        self::assertSame($updatedDestination, $readDestination);
        self::assertArrayNotHasKey('address_country', $readDestination);
    }

    private function buildGateway(): ShopwareCheckoutGateway
    {
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->method('load')->willReturnCallback(fn (string $token): array => $this->persisted[$token] ?? []);
        $persister->method('save')->willReturnCallback(function (string $token, array $parameters): void {
            $this->persisted[$token] = array_replace_recursive($this->persisted[$token] ?? [], $parameters);
        });

        $context = $this->salesChannelContext();
        $cartSessions = new CartSessionStore($persister);
        $sessionStore = new CheckoutSessionStore($persister);
        $contextResolver = $this->contextResolver($context);

        $cartGateway = new ShopwareCartGateway(
            $contextResolver,
            new RecordingCartLoadRoute($this->cart),
            new RecordingCartItemAddRoute(),
            new RecordingCartItemUpdateRoute(),
            new RecordingCartItemRemoveRoute(),
            $this->deleteRoute,
            new ShopwareCartMapper(),
            new ShopwareVersionDetector(versionOverride: '6.6.0.0'),
            $cartSessions,
            $this->createMock(AbstractProductListRoute::class),
            new EmbeddedSessionOffer(new EmbeddedAuthToken('app-secret')),
        );

        $continueUrls = $this->createMock(CheckoutContinueUrlBuilderInterface::class);
        $continueUrls->method('build')->willReturnCallback(static fn (string $id): string => 'https://shop.test/checkout/'.$id);
        $legalLinks = new CheckoutLegalLinkBuilder(
            $this->createMock(RouterInterface::class),
            $this->createMock(SystemConfigService::class),
            new SalesChannelBaseUrlResolver($this->createMock(EntityRepository::class)),
            $this->createMock(EntityRepository::class),
        );
        $mapper = new ShopwareCheckoutMapper(new ShopwareCartMapper(), new ShopwareOrderMapper());
        $permalinks = new OrderPermalinkBuilder();
        $paymentSelector = new CheckoutPaymentSelector(
            new CompletionPaymentGate($this->advertisedHandlers('com.shopware.invoice')),
            $this->applier,
            new PlacedOrderPaymentMethodGate(
                new ShopwareVersionDetector(versionOverride: '6.6.0.0'),
                $this->advertisedHandlers('com.shopware.invoice'),
                new SalesChannelPaymentMethods($this->createMock(EntityRepository::class), $this->createMock(AbstractPaymentMethodRoute::class)),
            ),
        );
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn($this->lockAcquirable);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);
        $completer = new CheckoutCompleter(
            $this->orderGateway,
            $mapper,
            $this->createMock(GuestCustomerContextProvisionerInterface::class),
            $sessionStore,
            $this->completionStore,
            $lockFactory,
            $continueUrls,
            $permalinks,
            new CompletionPaymentProcessor(
                $this->applier,
                $this->paymentGateway,
                $this->createMock(AbstractCartLoadRoute::class),
                $this->createMock(AbstractContextSwitchRoute::class),
                new PlacedOrderPaymentMethodGate(
                    new ShopwareVersionDetector(versionOverride: '6.6.0.0'),
                    $this->advertisedHandlers('com.shopware.invoice'),
                    new SalesChannelPaymentMethods($this->createMock(EntityRepository::class), $this->createMock(AbstractPaymentMethodRoute::class)),
                ),
            ),
            $legalLinks,
            // The completion store mock names no completed checkout, so no webhook is queued.
            new OrderWebhookEmitter(
                $this->completionStore,
                new UcpConfigService($this->createMock(UcpConfigRepositoryInterface::class), $this->createMock(LegacyConfigStoreInterface::class)),
                new SalesChannelViewProvider($this->createMock(EntityRepository::class), $this->createMock(AbstractSalesChannelTypeResolver::class)),
                $this->createMock(MessageBusInterface::class),
            ),
        );

        return new ShopwareCheckoutGateway(
            $cartGateway,
            $mapper,
            $sessionStore,
            $cartSessions,
            new CheckoutGuestAddressPayloadResolver($sessionStore),
            $continueUrls,
            $legalLinks,
            new ContextTokenGenerator(),
            $contextResolver,
            $this->completionStore,
            $this->orderGateway,
            $permalinks,
            $paymentSelector,
            $completer,
            new ShopwareShippingOptions($this->contextSwitchRoute(), class_exists(AbstractShippingCostRoute::class) ? $this->shippingCostRoute() : null),
            new ShopwareFulfillmentMapper(),
            new EmbeddedSessionOffer(new EmbeddedAuthToken('app-secret')),
        );
    }

    /**
     * Two priced options need the store-api shipping cost route, which Shopware ships since 6.7.11;
     * without it the checkout offers the context's method only.
     */
    private static function requireShippingCostRoute(): void
    {
        if (!class_exists(AbstractShippingCostRoute::class)) {
            static::markTestSkipped('The shipping cost route ships with Shopware 6.7.11.');
        }
    }

    private function contextSwitchRoute(): AbstractContextSwitchRoute
    {
        $route = $this->createMock(AbstractContextSwitchRoute::class);
        $route->method('switchContext')->willReturnCallback(function (RequestDataBag $data): ContextTokenResponse {
            $this->switchedShippingMethods[] = $data->getString('shippingMethodId');

            return new ContextTokenResponse('cart-token');
        });

        return $route;
    }

    /**
     * Prices `standard` at 4.95 and `express` at 12.95, whatever the cart.
     */
    private function shippingCostRoute(): AbstractShippingCostRoute
    {
        $date = new DeliveryDate(new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-12'));
        $costs = new ShippingCostCollection();
        $costs->set('standard', new ShippingCost(self::price(4.95), $date, self::shippingMethod('standard')));
        $costs->set('express', new ShippingCost(self::price(12.95), $date, self::shippingMethod('express')));

        $route = $this->createMock(AbstractShippingCostRoute::class);
        $route->method('shippingCostsCart')->willReturn(new ShippingCostRouteResponse($costs));

        return $route;
    }

    /**
     * Shopware delivers `product-a` with the context's shipping method.
     */
    private function deliverProductA(): void
    {
        $date = new DeliveryDate(new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-12'));
        $country = new CountryEntity();
        $country->setId('country-id');
        $positions = new DeliveryPositionCollection([
            new DeliveryPosition('product-a', $this->productLineItem('product-a', 'product-a', 1), 1, self::price(10.0), $date),
        ]);

        $this->cart->setDeliveries(new DeliveryCollection([
            new Delivery($positions, $date, self::shippingMethod('standard'), ShippingLocation::createFromCountry($country), self::price(4.95)),
        ]));
    }

    private static function shippingMethod(string $id): ShippingMethodEntity
    {
        $method = new ShippingMethodEntity();
        $method->setId($id);
        $method->setName(ucfirst($id));

        return $method;
    }

    private static function price(float $total): CalculatedPrice
    {
        return new CalculatedPrice($total, $total, new CalculatedTaxCollection(), new TaxRuleCollection());
    }

    private function createReadyCheckout(): void
    {
        $this->gateway->create(new CheckoutCreateCommand(
            [$this->ucpLineItem('product-a', 1)],
            buyer: new Buyer(email: 'ada@example.com'),
            extensions: ['fulfillment' => ['methods' => [['type' => 'shipping', 'destinations' => [self::DESTINATION]]]]],
        ), self::requestContext());
    }

    /**
     * Leaves the checkout as completing it leaves it: its session names the order and how its payment
     * stands, and the completion store knows the order.
     */
    private function placeOrderForCheckout(?string $transactionState = null): void
    {
        $this->createReadyCheckout();
        $this->completionStore->method('completedOrderId')->willReturn(self::ORDER_ID);
        $this->persisted['cart-token']['swagAgenticCommerce']['ucpCheckout'] = [
            ...$this->persisted['cart-token']['swagAgenticCommerce']['ucpCheckout'],
            'status' => null === $transactionState ? 'completed' : 'incomplete',
            'orderId' => self::ORDER_ID,
            'orderDeepLinkCode' => 'deep-link-code',
        ];

        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setDeepLinkCode('deep-link-code');
        $order->setCurrency($currency);
        $order->setPrice(new CartPrice(10.0, 10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));
        $order->setShippingCosts(new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId('order-customer-1');
        $orderCustomer->setEmail('ada@example.com');
        $orderCustomer->setFirstName('Ada');
        $orderCustomer->setLastName('Lovelace');
        $order->setOrderCustomer($orderCustomer);
        $lineItem = new OrderLineItemEntity();
        $lineItem->setId('line-a');
        $lineItem->setIdentifier('product-a');
        $lineItem->setReferencedId('product-a');
        $lineItem->setLabel('Product A');
        $lineItem->setType(LineItem::PRODUCT_LINE_ITEM_TYPE);
        $lineItem->setQuantity(1);
        $lineItem->setPrice(new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $order->setLineItems(new OrderLineItemCollection([$lineItem]));

        if (null !== $transactionState) {
            $state = new StateMachineStateEntity();
            $state->setTechnicalName($transactionState);
            $transaction = new OrderTransactionEntity();
            $transaction->setId('transaction-1');
            $transaction->setStateMachineState($state);
            $transaction->setCreatedAt(new \DateTimeImmutable());
            $order->setTransactions(new OrderTransactionCollection([$transaction]));
        }

        $this->orderGateway->method('getOrderForSalesChannelContext')->willReturn($order);
    }

    private function invoiceInstrument(): PaymentInstrument
    {
        return new PaymentInstrument('instrument-1', 'com.shopware.invoice', 'invoice');
    }

    private function salesChannelContext(): SalesChannelContext
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        // A headless channel has no storefront pages to link, so the legal links stay empty.
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setTypeId('f183ee5650cf4bdb8a774337575067a6');

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getToken')->willReturn('cart-token');
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getSalesChannelId')->willReturn('sales-channel-id');
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getShippingMethod')->willReturn(self::shippingMethod('standard'));

        return $context;
    }

    private function contextResolver(SalesChannelContext $salesChannelContext): SalesChannelContextResolver
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId('domain-id');
        $domain->setUrl('https://shop.test');
        $domain->setSalesChannelId('sales-channel-id');
        $domain->setLanguageId('language-id');
        $domain->setCurrencyId('currency-id');

        /** @var EntityRepository<SalesChannelDomainCollection>&MockObject $domainRepository */
        $domainRepository = $this->createMock(EntityRepository::class);
        $domainRepository->method('search')->willReturn(new EntitySearchResult(
            'sales_channel_domain',
            1,
            new SalesChannelDomainCollection([$domain]),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));

        return new SalesChannelContextResolver(
            new RequestSalesChannelResolver(new SalesChannelDomainResolver($domainRepository), new RequestStack()),
            new StaticSalesChannelContextService($salesChannelContext),
            $this->createMock(SalesChannelContextPersister::class),
            new SalesChannelLocaleSelector($this->createMock(AbstractLanguageRoute::class), $this->createMock(AbstractCurrencyRoute::class)),
            $this->createMock(AbstractContextSwitchRoute::class),
        );
    }

    private function productLineItem(string $id, string $referencedId, int $quantity): LineItem
    {
        return (new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE, $referencedId, $quantity))->setRemovable(true)->setStackable(true);
    }

    private function ucpLineItem(string $id, int $quantity): UcpLineItem
    {
        return new UcpLineItem(null, new Item($id), $quantity);
    }

    private static function requestContext(): RequestContext
    {
        return new RequestContext(
            Transport::Rest,
            new HttpRequest('POST', 'https://shop.test/ucp/2026-08-25/checkout-sessions'),
            RuntimeConfig::builder('https://shop.test')->build(),
            'request-id',
        );
    }

    /**
     * A sales channel that serves the embedded page: the embedded transport with embedded origins.
     */
    private static function embeddedRequestContext(): RequestContext
    {
        $configured = RuntimeConfig::builder('https://shop.test')->build();

        return new RequestContext(
            Transport::Rest,
            new HttpRequest('POST', 'https://shop.test/ucp/checkout-sessions'),
            $configured->toBuilder()
                ->withTenantId('sales-channel-id')
                ->withTransport($configured->transport->withEnabled([Transport::Rest, Transport::Embedded], [])->withAllowedEmbeddedOrigins(['https://host.example'])->withEmbeddedFrameAncestors(['https://host.example']))
                ->build(),
            'request-id',
        );
    }
}
