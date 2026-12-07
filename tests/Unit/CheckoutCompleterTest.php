<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartLoadRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartResponse;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\AgenticCommerce\AgenticFiles\SalesChannelBaseUrlResolver;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\System\SalesChannel\AbstractSalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompleter;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutContinueUrlBuilderInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutLegalLinkBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AbstractCompletionPaymentApplier;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AdvertisedPaymentHandlers;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentException;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentProcessor;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\PlacedOrderPaymentMethodGate;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Customer\GuestCustomerContextProvisionerInterface;
use Swag\AgenticCommerce\Ucp\Gateway\OrderGatewayInterface;
use Swag\AgenticCommerce\Ucp\Gateway\OrderPaymentGatewayInterface;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCartMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCheckoutMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderMapper;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessage;
use Swag\AgenticCommerce\Ucp\Payment\SalesChannelPaymentMethods;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\RouterInterface;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Domain\Common\JsonObject;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Profile\PlatformProfile;
use Ucp\Sdk\Domain\Profile\ProfileEntity;
use Ucp\Sdk\Error\BusinessOutcomeException;
use Ucp\Sdk\Error\MessageSeverity;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
#[CoversClass(CheckoutCompleter::class)]
final class CheckoutCompleterTest extends TestCase
{
    use BuildsUcpRequestContext;

    private const CHECKOUT_ID = 'checkout-token';
    private const CUSTOMER_TOKEN = 'customer-token';
    private const ORDER_ID = '00000000000000000000000000000001';
    private const PAYMENT_METHOD_ID = '00000000000000000000000000000003';
    private const REDIRECT_URL = 'https://psp.example/pay/1';

    /** @var list<array{string, array<string, mixed>}> the payload written per context token, in order */
    private array $saves = [];

    /** @var list<string> */
    private array $calls = [];

    /** @var list<object> */
    private array $webhookMessages = [];

    private OrderGatewayInterface&MockObject $orderGateway;

    private GuestCustomerContextProvisionerInterface&MockObject $provisioner;

    private CheckoutCompletionStoreInterface&MockObject $completionStore;

    private LockFactory&MockObject $lockFactory;

    private SharedLockInterface&MockObject $lock;

    private AbstractCompletionPaymentApplier&MockObject $applier;

    private OrderPaymentGatewayInterface&MockObject $paymentGateway;

    private AbstractCartLoadRoute&MockObject $cartLoadRoute;

    private SalesChannelContext&MockObject $customerContext;

    private CheckoutCompleter $completer;

    protected function setUp(): void
    {
        $this->saves = [];
        $this->calls = [];
        $this->webhookMessages = [];

        $this->customerContext = $this->context(self::CUSTOMER_TOKEN);
        $this->orderGateway = $this->createMock(OrderGatewayInterface::class);
        $this->provisioner = $this->createMock(GuestCustomerContextProvisionerInterface::class);
        $this->provisioner->method('ensureGuestCustomer')->willReturn($this->customerContext);
        $this->completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $this->completionStore->method('complete')->willReturnCallback(function (): void {
            $this->calls[] = 'completion-row';
        });
        $this->completionStore->method('completedCheckoutId')->willReturn(self::CHECKOUT_ID);
        $this->completionStore->method('orderPlatform')->willReturn(new OrderPlatform('platform-scope', 'https://platform.test/webhooks', 'https://shop.test'));
        $this->lock = $this->createMock(SharedLockInterface::class);
        $this->lock->method('acquire')->willReturn(true);
        $this->lockFactory = $this->createMock(LockFactory::class);
        $this->lockFactory->method('createLock')->willReturn($this->lock);
        $this->applier = $this->createMock(AbstractCompletionPaymentApplier::class);
        $this->applier->method('apply')->willReturnArgument(1);
        $this->paymentGateway = $this->createMock(OrderPaymentGatewayInterface::class);
        $this->cartLoadRoute = $this->createMock(AbstractCartLoadRoute::class);
        $this->cartLoadRoute->method('load')->willReturn($this->cartResponse(10.0));

        $this->completer = $this->buildCompleter();
    }

    #[Test]
    public function testACheckoutThatIsAlreadyCompletedIsLeftToTheCallerToReplayWithoutTakingTheLock(): void
    {
        $this->completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $this->completionStore->method('completedOrderId')->willReturn(self::ORDER_ID);
        $this->lockFactory->expects(static::never())->method('createLock');

        self::assertNull($this->buildCompleter()->complete(self::CHECKOUT_ID, [], new Cart('cart'), $this->context('cart'), self::ucpRequestContext(), CheckoutStatus::ReadyForComplete));
    }

    #[Test]
    public function testACheckoutCompletedWhileWaitingForTheLockIsLeftToTheCallerToReplay(): void
    {
        $this->completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $this->completionStore->method('completedOrderId')->willReturnOnConsecutiveCalls(null, self::ORDER_ID);
        $this->lock->expects(static::once())->method('release');
        $this->orderGateway->expects(static::never())->method('placeOrder');

        self::assertNull($this->buildCompleter()->complete(self::CHECKOUT_ID, [], new Cart('cart'), $this->context('cart'), self::ucpRequestContext(), CheckoutStatus::ReadyForComplete));
    }

    #[Test]
    public function testACompletionWhileAnotherOneIsProcessingIsRefusedAsAnInvalidRequest(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $this->lockFactory = $this->createMock(LockFactory::class);
        $this->lockFactory->method('createLock')->willReturn($lock);
        $this->orderGateway->expects(static::never())->method('placeOrder');

        try {
            $this->buildCompleter()->complete(self::CHECKOUT_ID, [], new Cart('cart'), $this->context('cart'), self::ucpRequestContext(), CheckoutStatus::ReadyForComplete);
            self::fail('A completion that finds the checkout locked must be refused.');
        } catch (UcpProtocolException $exception) {
            self::assertSame(ProtocolErrorCode::InvalidRequest, $exception->errorCode);
            self::assertStringStartsWith('Checkout completion is already processing', $exception->getMessage());
        }
    }

    #[Test]
    public function testThePlacedOrderIsTiedToTheCheckoutBeforeItsPaymentRunsAndTheCheckoutIsCompleted(): void
    {
        $this->orderGateway->method('placeOrder')->willReturn($this->order());
        $this->paymentGateway->expects(static::once())->method('pay')->willReturnCallback(function (): ?string {
            $this->calls[] = 'payment';

            return null;
        });

        $checkout = $this->complete();

        self::assertSame(['completion-row', 'order-webhook', 'payment'], $this->calls);
        self::assertSame(CheckoutStatus::Completed, $checkout->status);
        self::assertSame(self::CHECKOUT_ID, $checkout->id);
        self::assertSame(['id' => self::ORDER_ID, 'permalink_url' => 'https://shop.test/account/order/deep-link-code'], $checkout->order);
        self::assertSame('ada@example.com', $checkout->buyer?->email);
    }

    #[Test]
    public function testTheCompletionQueuesTheOrderWebhookForTheUrlThePlatformPublished(): void
    {
        $this->orderGateway->method('placeOrder')->willReturn($this->order());

        $this->complete();

        self::assertEquals([new OrderWebhookMessage(self::ORDER_ID, 'sales-channel-id', 'https://platform.test/webhooks', 'https://shop.test')], $this->webhookMessages);
    }

    #[Test]
    public function testTheCompletionRecordsThePlatformItsWebhookUrlAndTheBusinessProfileItUsed(): void
    {
        $this->orderGateway->method('placeOrder')->willReturn($this->order());
        $this->completionStore->expects(static::once())->method('complete')->with(
            self::CHECKOUT_ID,
            self::ORDER_ID,
            new OrderPlatform(hash('sha256', 'https://platform.test/profile.json'), 'https://platform.test/webhooks', 'https://shop.test'),
        );
        $platformProfile = new PlatformProfile('https://platform.test/profile.json', '2026-08-25', capabilities: [
            'dev.ucp.shopping.order' => [new ProfileEntity('dev.ucp.shopping.order', '2026-08-25', config: new JsonObject(['webhook_url' => 'https://platform.test/webhooks']))],
        ]);

        $this->completer->complete(
            self::CHECKOUT_ID,
            $this->session(),
            new Cart('cart'),
            $this->context('cart'),
            self::ucpRequestContext()->withAttribute(RequestContext::ATTR_PLATFORM_PROFILE, $platformProfile),
            CheckoutStatus::ReadyForComplete,
            $this->instrument(),
        );
    }

    #[Test]
    public function testTheSessionIsWrittenUnderTheRotatedTokenAndUnderTheCheckoutIdWithTheOrderAndItsPayment(): void
    {
        $this->orderGateway->method('placeOrder')->willReturn($this->order());

        $this->complete();

        $placedSessions = array_values(array_filter($this->saves, static fn (array $save): bool => 'completed' === ($save[1]['swagAgenticCommerce']['ucpCheckout']['status'] ?? null)));
        self::assertSame([self::CUSTOMER_TOKEN, self::CHECKOUT_ID], array_column($placedSessions, 0));
        $session = $placedSessions[0][1]['swagAgenticCommerce']['ucpCheckout'];
        self::assertSame(self::ORDER_ID, $session['orderId']);
        self::assertSame('deep-link-code', $session['orderDeepLinkCode']);
        self::assertSame(self::CUSTOMER_TOKEN, $session['shopwareContextToken']);
    }

    #[Test]
    public function testTheCartIsRetokenizedToTheContextOfTheRegisteredGuest(): void
    {
        $cart = new Cart('stale-token');
        $this->orderGateway->expects(static::once())->method('placeOrder')->willReturnCallback(
            function (Cart $orderedCart) use ($cart): OrderEntity {
                self::assertSame($cart, $orderedCart);
                self::assertSame(self::CUSTOMER_TOKEN, $orderedCart->getToken());

                return $this->order();
            },
        );

        $this->completer->complete(self::CHECKOUT_ID, $this->session(), $cart, $this->context('stale-token'), self::ucpRequestContext(), CheckoutStatus::ReadyForComplete, $this->instrument());
    }

    #[Test]
    public function testThePresentedInstrumentReachesTheOrderPlacement(): void
    {
        $instrument = $this->instrument();
        $this->orderGateway->expects(static::once())->method('placeOrder')->with(static::anything(), static::anything(), $instrument)->willReturn($this->order());

        $this->completer->complete(self::CHECKOUT_ID, $this->session(), new Cart('cart'), $this->context('cart'), self::ucpRequestContext(), CheckoutStatus::ReadyForComplete, $instrument);
    }

    #[Test]
    public function testTheOrderPlacementIsMarkedAsAnAgentCompletionForItsDurationOnly(): void
    {
        $frameworkContext = Context::createDefaultContext();
        $this->customerContext->method('getContext')->willReturn($frameworkContext);
        $this->orderGateway->expects(static::once())->method('placeOrder')->willReturnCallback(function () use ($frameworkContext): OrderEntity {
            self::assertTrue($frameworkContext->hasState(CheckoutCompleter::AGENT_COMPLETION_STATE), 'OrderPlacedSubscriber must leave this order to the completer');

            return $this->order();
        });

        $this->complete();

        self::assertFalse($frameworkContext->hasState(CheckoutCompleter::AGENT_COMPLETION_STATE));
    }

    #[Test]
    public function testAPaymentThatRedirectsTheBuyerAnswersRequiresEscalationAtTheRedirectAndConfirmsNoOrder(): void
    {
        $this->orderGateway->method('placeOrder')->willReturn($this->order());
        $this->paymentGateway->method('pay')->willReturn(self::REDIRECT_URL);

        $checkout = $this->complete();

        self::assertSame(CheckoutStatus::RequiresEscalation, $checkout->status);
        self::assertSame(self::REDIRECT_URL, $checkout->continueUrl);
        self::assertNull($checkout->order);
        self::assertSame(['payment_requires_buyer_input'], $this->messageCodes($checkout));
    }

    #[Test]
    public function testAFailedPaymentAnswersIncompleteAndKeepsTheOrderAndItsCompletion(): void
    {
        $this->orderGateway->method('placeOrder')->willReturn($this->order());
        $this->paymentGateway->method('pay')->willThrowException(new \RuntimeException('Card declined.'));

        $checkout = $this->complete();

        self::assertSame(CheckoutStatus::Incomplete, $checkout->status);
        self::assertNull($checkout->order);
        self::assertSame(['payment_failed'], $this->messageCodes($checkout));
        self::assertSame(MessageSeverity::Recoverable, $checkout->messages[0]->severity);
        self::assertContains('completion-row', $this->calls);
    }

    #[Test]
    public function testAnOrderShopwareStoredDespiteAFailedPaymentIsKeptAndCannotBePaidAgain(): void
    {
        $this->orderGateway->method('placeOrder')->willThrowException(CartException::invalidPaymentButOrderStored(self::ORDER_ID));
        $this->orderGateway->method('getOrderForSalesChannelContext')->with(self::ORDER_ID)->willReturn($this->order());
        $this->paymentGateway->expects(static::never())->method('pay');

        $checkout = $this->complete();

        self::assertSame(CheckoutStatus::Incomplete, $checkout->status);
        self::assertSame(MessageSeverity::Unrecoverable, $checkout->messages[0]->severity);
        self::assertContains('completion-row', $this->calls);
    }

    #[Test]
    public function testAnyOtherFailureOfTheOrderPlacementPropagatesAfterSavingTheSessionWithTheRotatedToken(): void
    {
        $this->orderGateway->method('placeOrder')->willThrowException(new \RuntimeException('The order route is broken.'));
        $this->lock->expects(static::once())->method('release');

        try {
            $this->complete();
            self::fail('The failure must reach the caller.');
        } catch (\RuntimeException $exception) {
            self::assertSame('The order route is broken.', $exception->getMessage());
        }

        self::assertSame([self::CUSTOMER_TOKEN, self::CHECKOUT_ID], array_column($this->saves, 0));
        self::assertSame('open', $this->saves[0][1]['swagAgenticCommerce']['ucpCheckout']['status']);
        self::assertNotContains('completion-row', $this->calls);
    }

    #[Test]
    public function testAnInstrumentTheApplierRefusesKeepsTheStatusWithOneRecoverablePaymentFailedAndPlacesNoOrder(): void
    {
        $this->applier = $this->createMock(AbstractCompletionPaymentApplier::class);
        $this->applier->method('apply')->willThrowException(CompletionPaymentException::paymentMethodUnavailable('com.shopware.invoice'));
        $this->completer = $this->buildCompleter();
        $this->orderGateway->expects(static::never())->method('placeOrder');

        $checkout = $this->complete();

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertSame(['payment_failed'], $this->messageCodes($checkout));
        self::assertSame('$.payment.instruments[0]', $checkout->messages[0]->path);
        self::assertSame(MessageSeverity::Recoverable, $checkout->messages[0]->severity);
        self::assertSame('open', $this->saves[0][1]['swagAgenticCommerce']['ucpCheckout']['status']);
    }

    #[Test]
    public function testTheBusinessOutcomeExceptionOfAReplacementApplierIsRefusedLikeTheInternalOne(): void
    {
        $this->applier = $this->createMock(AbstractCompletionPaymentApplier::class);
        $this->applier->method('apply')->willThrowException(new BusinessOutcomeException('payment_failed', 'The instrument is not accepted for this buyer.'));
        $this->completer = $this->buildCompleter();
        $this->orderGateway->expects(static::never())->method('placeOrder');

        $checkout = $this->complete();

        self::assertSame('The instrument is not accepted for this buyer.', $checkout->messages[0]->content);
    }

    #[Test]
    public function testAPaymentMethodThatChangesTheTotalIsRefusedWithoutPlacingAnOrder(): void
    {
        $this->cartLoadRoute = $this->createMock(AbstractCartLoadRoute::class);
        $this->cartLoadRoute->method('load')->willReturnOnConsecutiveCalls($this->cartResponse(10.0), $this->cartResponse(12.5));
        $this->completer = $this->buildCompleter();
        $this->orderGateway->expects(static::never())->method('placeOrder');

        $checkout = $this->complete();

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertStringContainsString('changes the total', $checkout->messages[0]->content);
    }

    #[Test]
    public function testAnOrderWhosePaymentFailedIsPaidAgainAndTheNewStatusSaved(): void
    {
        $this->orderGateway->method('getOrderForSalesChannelContext')->willReturn($this->order(OrderTransactionStates::STATE_FAILED));
        $this->paymentGateway->expects(static::once())->method('pay')->willReturn(null);
        $this->paymentGateway->expects(static::once())->method('changePaymentMethod');

        $checkout = $this->completer->retryPayment(self::CHECKOUT_ID, self::ORDER_ID, $this->customerContext, self::ucpRequestContext(), $this->instrument());

        self::assertSame(CheckoutStatus::Completed, $checkout->status);
        self::assertSame('completed', $this->saves[0][1]['swagAgenticCommerce']['ucpCheckout']['status']);
    }

    #[Test]
    public function testAnOrderThatAnotherRequestPaidInTheMeantimeIsNotPaidAgain(): void
    {
        $this->orderGateway->method('getOrderForSalesChannelContext')->willReturn($this->order(OrderTransactionStates::STATE_PAID));
        $this->paymentGateway->expects(static::never())->method('pay');
        $this->lock->expects(static::once())->method('release');

        $checkout = $this->completer->retryPayment(self::CHECKOUT_ID, self::ORDER_ID, $this->customerContext, self::ucpRequestContext(), $this->instrument());

        self::assertSame(CheckoutStatus::Completed, $checkout->status);
        self::assertSame([], $this->saves);
    }

    #[Test]
    public function testAFailedOrderIsMarkedReadyToPayAgainWithoutPaying(): void
    {
        $this->orderGateway->method('getOrderForSalesChannelContext')->willReturn($this->order(OrderTransactionStates::STATE_FAILED));
        $this->paymentGateway->expects(static::never())->method('pay');

        $checkout = $this->completer->markReadyToPayAgain(self::CHECKOUT_ID, self::ORDER_ID, $this->customerContext, self::ucpRequestContext());

        self::assertSame(CheckoutStatus::ReadyForComplete, $checkout->status);
        self::assertSame('ready_for_complete', $this->saves[0][1]['swagAgenticCommerce']['ucpCheckout']['status']);
    }

    #[Test]
    public function testAFailedOrderThatCannotBePaidAgainIsSavedAsUnrecoverableWithTheRefusal(): void
    {
        $this->orderGateway->method('getOrderForSalesChannelContext')->willReturn($this->order(OrderTransactionStates::STATE_FAILED));
        $refusal = new Message(\Ucp\Sdk\Domain\Common\MessageType::Error, 'No advertised handler can pay this order.', 'payment_failed', '$.payment.instruments', 'plain', MessageSeverity::Unrecoverable);

        $checkout = $this->completer->markCannotBePaidAgain(self::CHECKOUT_ID, self::ORDER_ID, $this->customerContext, self::ucpRequestContext(), $refusal);

        self::assertSame(CheckoutStatus::Incomplete, $checkout->status);
        self::assertSame([$refusal], $checkout->messages);
        self::assertFalse($this->saves[0][1]['swagAgenticCommerce']['ucpCheckout']['paymentRetryable']);
    }

    #[Test]
    public function testMarkingAnOrderWhileACompletionIsRunningIsRefused(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $this->lockFactory = $this->createMock(LockFactory::class);
        $this->lockFactory->method('createLock')->willReturn($lock);

        $this->expectException(UcpProtocolException::class);

        $this->buildCompleter()->markReadyToPayAgain(self::CHECKOUT_ID, self::ORDER_ID, $this->customerContext, self::ucpRequestContext());
    }

    #[Test]
    public function testAProbeOfACheckoutNoCompletionIsRunningForTakesAndReleasesTheLock(): void
    {
        $this->lock->expects(static::once())->method('release');

        $this->completer->assertNotCompleting(self::CHECKOUT_ID, 'sales-channel-id');
    }

    #[Test]
    public function testAProbeOfACheckoutACompletionIsRunningForIsRefused(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $this->lockFactory = $this->createMock(LockFactory::class);
        $this->lockFactory->method('createLock')->willReturn($lock);

        $this->expectException(UcpProtocolException::class);

        $this->buildCompleter()->assertNotCompleting(self::CHECKOUT_ID, 'sales-channel-id');
    }

    private function complete(): Checkout
    {
        $checkout = $this->completer->complete(self::CHECKOUT_ID, $this->session(), new Cart('cart'), $this->context('cart'), self::ucpRequestContext(), CheckoutStatus::ReadyForComplete, $this->instrument());
        self::assertNotNull($checkout);

        return $checkout;
    }

    /**
     * @return array<string, mixed>
     */
    private function session(): array
    {
        return [
            'status' => 'open',
            'buyer' => ['email' => 'ada@example.com', 'firstName' => 'Ada', 'lastName' => 'Lovelace', 'phoneNumber' => null],
            'guestAddress' => ['street' => '1 Test Street', 'zipcode' => 'SW1A 1AA', 'city' => 'London'],
        ];
    }

    private function instrument(): PaymentInstrument
    {
        return new PaymentInstrument('instrument-1', 'com.shopware.invoice', 'invoice');
    }

    /**
     * @return list<string|null>
     */
    private function messageCodes(Checkout $checkout): array
    {
        return array_map(static fn (Message $message): ?string => $message->code, $checkout->messages);
    }

    private function buildCompleter(): CheckoutCompleter
    {
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->method('load')->willReturn([]);
        $persister->method('save')->willReturnCallback(function (string $token, array $parameters): void {
            $this->saves[] = [$token, $parameters];
        });
        $paymentMethods = new SalesChannelPaymentMethods($this->createMock(EntityRepository::class), $this->createMock(\Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute::class));
        $continueUrls = $this->createMock(CheckoutContinueUrlBuilderInterface::class);
        $continueUrls->method('build')->willReturnCallback(static fn (string $id): string => 'https://shop.test/checkout/'.$id);

        return new CheckoutCompleter(
            $this->orderGateway,
            new ShopwareCheckoutMapper(new ShopwareCartMapper(), new ShopwareOrderMapper()),
            $this->provisioner,
            new CheckoutSessionStore($persister),
            $this->completionStore,
            $this->lockFactory,
            $continueUrls,
            new OrderPermalinkBuilder(),
            new CompletionPaymentProcessor(
                $this->applier,
                $this->paymentGateway,
                $this->cartLoadRoute,
                $this->createMock(AbstractContextSwitchRoute::class),
                new PlacedOrderPaymentMethodGate(new ShopwareVersionDetector(versionOverride: '6.6.0.0'), new AdvertisedPaymentHandlers([]), $paymentMethods),
            ),
            new CheckoutLegalLinkBuilder(
                $this->createMock(RouterInterface::class),
                $this->createMock(SystemConfigService::class),
                new SalesChannelBaseUrlResolver($this->createMock(EntityRepository::class)),
                $this->createMock(EntityRepository::class),
            ),
            new OrderWebhookEmitter(
                $this->completionStore,
                new UcpConfigService($this->createMock(UcpConfigRepositoryInterface::class), $this->createMock(LegacyConfigStoreInterface::class)),
                new SalesChannelViewProvider($this->createMock(EntityRepository::class), $this->createMock(AbstractSalesChannelTypeResolver::class)),
                $this->messageBus(),
            ),
        );
    }

    private function messageBus(): MessageBusInterface
    {
        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->calls[] = 'order-webhook';
            $this->webhookMessages[] = $message;

            return new Envelope($message);
        });

        return $messageBus;
    }

    private function context(string $token): SalesChannelContext&MockObject
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        // A headless channel has no storefront pages to link, so the legal links stay empty.
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setTypeId('f183ee5650cf4bdb8a774337575067a6');
        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setId(self::PAYMENT_METHOD_ID);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getToken')->willReturn($token);
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getSalesChannelId')->willReturn('sales-channel-id');
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getPaymentMethod')->willReturn($paymentMethod);

        return $context;
    }

    private function cartResponse(float $total): CartResponse
    {
        $cart = new Cart('cart');
        $cart->setPrice(new CartPrice($total, $total, $total, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        return new CartResponse($cart);
    }

    private function order(?string $transactionState = null): OrderEntity
    {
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

        if (null !== $transactionState) {
            $state = new StateMachineStateEntity();
            $state->setTechnicalName($transactionState);
            $transaction = new OrderTransactionEntity();
            $transaction->setId('transaction-1');
            $transaction->setStateMachineState($state);
            $transaction->setCreatedAt(new \DateTimeImmutable());
            $order->setTransactions(new OrderTransactionCollection([$transaction]));
        }

        return $order;
    }
}
