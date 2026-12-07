<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Order;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Swag\AgenticCommerce\System\SalesChannel\AbstractSalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompleter;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Order\OrderPlacedSubscriber;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessage;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[CoversClass(OrderPlacedSubscriber::class)]
final class OrderPlacedSubscriberTest extends TestCase
{
    private const CHECKOUT_ID = 'checkout-token';
    private const ROTATED_TOKEN = 'rotated-context-token';
    private const ORDER_ID = '99999999999999999999999999999999';
    private const SALES_CHANNEL_ID = '22222222222222222222222222222222';
    private const DEEP_LINK_CODE = 'sQ3-deep-link-code_9';
    private const LOCK_KEY = CheckoutCompleter::LOCK_KEY_PREFIX.self::CHECKOUT_ID.'.'.self::SALES_CHANNEL_ID;
    private const WEBHOOK_URL = 'https://agent.example/webhook';
    private const SHOP_URL = 'https://shop.example';

    /** @var array<string, mixed> the checkout session stored under the buyer's context token */
    private array $metadata = [];

    private ?string $completedOrderId = null;

    private ?OrderPlatform $recordedPlatform = null;

    private ?\Throwable $completionFailure = null;

    /** @var list<string> */
    private array $calls = [];

    /** @var array<string, array<string, mixed>> the checkout sessions written, by token */
    private array $sessionWrites = [];

    private LockFactory $lockFactory;

    private ?LoggerInterface $logger = null;

    private Context $frameworkContext;

    protected function setUp(): void
    {
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->frameworkContext = Context::createDefaultContext();
        $this->metadata = [
            'status' => 'ready_for_complete',
            'buyer' => ['email' => 'agent-buyer@example.com', 'firstName' => 'Agent', 'lastName' => 'Buyer'],
            'shopwareContextToken' => self::CHECKOUT_ID,
        ];
    }

    #[Test]
    public function testSubscribesToCheckoutOrderPlaced(): void
    {
        self::assertSame([CheckoutOrderPlacedEvent::class => 'onOrderPlaced'], OrderPlacedSubscriber::getSubscribedEvents());
    }

    #[Test]
    public function testABuyerPlacedOrderCompletesTheCheckoutAndQueuesTheOrderWebhook(): void
    {
        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        // The session comes before the completion row: a reader that finds the row needs the rotated context token.
        self::assertSame(
            ['load', 'completedOrderId', 'session:'.self::ROTATED_TOKEN, 'session:'.self::CHECKOUT_ID, 'complete', 'webhook'],
            $this->calls,
        );
    }

    #[Test]
    public function testTheCompletedSessionStatesTheOrderTheBuyerAndTheCheckout(): void
    {
        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        $session = $this->sessionWrites[self::CHECKOUT_ID];
        self::assertSame('completed', $session['status']);
        self::assertSame(self::CHECKOUT_ID, $session['ucpCheckoutId']);
        self::assertSame(self::ROTATED_TOKEN, $session['shopwareContextToken']);
        self::assertSame(self::ORDER_ID, $session['orderId']);
        self::assertSame(self::DEEP_LINK_CODE, $session['orderDeepLinkCode']);
        // The buyer typed their own data into the shop, so the order's customer wins over the agent's buyer.
        self::assertSame(['email' => 'buyer@example.com', 'firstName' => 'Store', 'lastName' => 'Buyer', 'phoneNumber' => null], $session['buyer']);
        self::assertSame($session, $this->sessionWrites[self::ROTATED_TOKEN]);
    }

    #[Test]
    public function testTheCompletionRecordsThePlatformThatCreatedTheCheckout(): void
    {
        $this->metadata['platform'] = ['scope' => 'platform-scope', 'webhookUrl' => 'https://platform.example/orders', 'businessBaseUri' => 'https://ucp.shop.example'];

        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        self::assertEquals(new OrderPlatform('platform-scope', 'https://platform.example/orders', 'https://ucp.shop.example'), $this->recordedPlatform);
    }

    #[Test]
    public function testTheOrderWebhookGoesToThePlatformThatCreatedTheCheckout(): void
    {
        $this->metadata['platform'] = ['scope' => 'platform-scope', 'webhookUrl' => 'https://platform.example/orders', 'businessBaseUri' => 'https://ucp.shop.example'];
        $queued = [];

        $this->subscriber($queued)->onOrderPlaced($this->event($this->order()));

        self::assertEquals([new OrderWebhookMessage(self::ORDER_ID, self::SALES_CHANNEL_ID, 'https://platform.example/orders', 'https://ucp.shop.example')], $queued);
    }

    #[Test]
    public function testTheOrderWebhookOfASessionWithoutAPlatformGoesToTheOverrideUnderTheChannelsDomain(): void
    {
        $queued = [];
        $this->subscriber($queued)->onOrderPlaced($this->event($this->order()));

        self::assertNull($this->recordedPlatform);
        self::assertEquals([new OrderWebhookMessage(self::ORDER_ID, self::SALES_CHANNEL_ID, self::WEBHOOK_URL, self::SHOP_URL)], $queued);
    }

    #[Test]
    public function testABuyerPlacedOrderAwaitingAnExternalPaymentIsRecordedInProgress(): void
    {
        $this->subscriber()->onOrderPlaced($this->event($this->orderAwaitingPaymentAt('Swag\\PayPal\\Checkout\\Payment\\Handler\\PayPalPaymentHandler')));

        $session = $this->sessionWrites[self::CHECKOUT_ID];
        self::assertSame('complete_in_progress', $session['status']);
        self::assertTrue($session[CompletionPaymentResult::SESSION_BUYER_PAYS_KEY]);
    }

    #[Test]
    public function testAnExplicitCheckoutIdWinsOverTheStoredToken(): void
    {
        // A session saved after token rotation stores a shopwareContextToken that is no longer
        // the checkout id; the explicit key keeps the completion on the right checkout.
        $this->metadata = [
            'status' => 'ready_for_complete',
            'shopwareContextToken' => self::ROTATED_TOKEN,
            'ucpCheckoutId' => self::CHECKOUT_ID,
        ];

        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        self::assertArrayHasKey(self::CHECKOUT_ID, $this->sessionWrites);
        self::assertContains('complete', $this->calls);
    }

    #[Test]
    public function testAgentDrivenCompletionIsSkipped(): void
    {
        $this->frameworkContext->addState(CheckoutCompleter::AGENT_COMPLETION_STATE);

        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        self::assertSame([], $this->calls);
    }

    #[Test]
    public function testAnInFlightAgentCompletionBacksOff(): void
    {
        $heldLock = $this->lockFactory->createLock(self::LOCK_KEY, 300.0);
        self::assertTrue($heldLock->acquire(false));

        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        self::assertSame(['load'], $this->calls);
        self::assertTrue($heldLock->isAcquired(), 'The completer\'s lock must stay with the completer');
    }

    #[Test]
    public function testAnOrderWithoutAUcpCheckoutIsIgnored(): void
    {
        $this->metadata = [];

        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        self::assertSame(['load'], $this->calls);
    }

    #[Test]
    public function testAnAlreadyRecordedCheckoutIsLeftAlone(): void
    {
        $this->completedOrderId = self::ORDER_ID;

        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        self::assertSame(['load', 'completedOrderId'], $this->calls);
    }

    #[Test]
    public function testASecondOrderOnACompletedSessionIsIgnored(): void
    {
        // After the first completion the rotated token's session reads status completed; a later
        // order on that session must not write another record.
        $this->metadata = [
            'status' => 'completed',
            'shopwareContextToken' => self::ROTATED_TOKEN,
            'ucpCheckoutId' => self::CHECKOUT_ID,
            'orderId' => self::ORDER_ID,
        ];

        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        self::assertSame(['load'], $this->calls);
    }

    #[Test]
    public function testACanceledCheckoutIsNotCompleted(): void
    {
        $this->metadata['status'] = 'canceled';

        $this->subscriber()->onOrderPlaced($this->event($this->order()));

        self::assertSame(['load'], $this->calls);
    }

    #[Test]
    public function testAFailedRecordingIsLoggedAndDoesNotFailTheOrder(): void
    {
        $this->completionFailure = new \RuntimeException('insert failed');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())
            ->method('error')
            ->with(
                'Recording the UCP checkout completion failed.',
                self::callback(static fn (array $context): bool => self::ORDER_ID === $context['orderId'] && $context['exception'] instanceof \RuntimeException),
            );

        $this->subscriber()->onOrderPlaced($this->event($this->order(withCustomer: false)));

        self::assertNotContains('webhook', $this->calls);
        self::assertTrue($this->lockFactory->createLock(self::LOCK_KEY)->acquire(false), 'The lock must be released after a failed recording');
        // Without an order customer the agent-supplied session buyer is the fallback.
        self::assertSame('agent-buyer@example.com', $this->sessionWrites[self::CHECKOUT_ID]['buyer']['email']);
    }

    /**
     * @param list<object> $queued
     */
    private function subscriber(array &$queued = []): OrderPlacedSubscriber
    {
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->method('load')->willReturnCallback(function (string $token): array {
            $this->calls[] = 'load';

            return self::ROTATED_TOKEN === $token && [] !== $this->metadata ? ['swagAgenticCommerce' => ['ucpCheckout' => $this->metadata]] : [];
        });
        $persister->method('save')->willReturnCallback(function (string $token, array $payload): void {
            $this->calls[] = 'session:'.$token;
            $this->sessionWrites[$token] = $payload['swagAgenticCommerce']['ucpCheckout'];
        });

        $completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $completionStore->method('completedOrderId')->willReturnCallback(function (): ?string {
            $this->calls[] = 'completedOrderId';

            return $this->completedOrderId;
        });
        $completionStore->method('complete')->willReturnCallback(function (string $checkoutId, string $orderId, ?OrderPlatform $platform = null): void {
            if (null !== $this->completionFailure) {
                throw $this->completionFailure;
            }
            $this->calls[] = 'complete';
            $this->completedOrderId = $orderId;
            $this->recordedPlatform = $platform;
        });
        $completionStore->method('completedCheckoutId')->willReturnCallback(fn (): ?string => null === $this->completedOrderId ? null : self::CHECKOUT_ID);
        $completionStore->method('orderPlatform')->willReturnCallback(fn (): ?OrderPlatform => $this->recordedPlatform);

        $configRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $configRepository->method('find')->willReturn(UcpConfig::fromArray(['agentAllowlist' => ['agent.example'], 'webhookUrlOverride' => self::WEBHOOK_URL]));

        $domain = new SalesChannelDomainEntity();
        $domain->setId('domain-1');
        $domain->setUrl(self::SHOP_URL);
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(self::SALES_CHANNEL_ID);
        $salesChannel->setDomains(new SalesChannelDomainCollection([$domain]));
        $salesChannelRepository = $this->createMock(EntityRepository::class);
        $salesChannelRepository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult('sales_channel', 1, new SalesChannelCollection([$salesChannel]), null, $criteria, $context),
        );

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(function (object $message) use (&$queued): Envelope {
            $this->calls[] = 'webhook';
            $queued[] = $message;

            return new Envelope($message);
        });

        // On cores whose event does not carry the SalesChannelContext, the subscriber reads it
        // from the ordering request.
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $this->salesChannelContext());
        $requestStack = new RequestStack();
        $requestStack->push($request);

        return new OrderPlacedSubscriber(
            new CheckoutSessionStore($persister),
            $completionStore,
            new OrderWebhookEmitter(
                $completionStore,
                new UcpConfigService($configRepository, $this->createMock(LegacyConfigStoreInterface::class)),
                new SalesChannelViewProvider($salesChannelRepository, $this->createMock(AbstractSalesChannelTypeResolver::class)),
                $messageBus,
            ),
            $this->lockFactory,
            $requestStack,
            $this->logger,
        );
    }

    private function order(bool $withCustomer = true): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setSalesChannelId(self::SALES_CHANNEL_ID);
        $order->setDeepLinkCode(self::DEEP_LINK_CODE);

        if ($withCustomer) {
            $orderCustomer = new OrderCustomerEntity();
            $orderCustomer->setEmail('buyer@example.com');
            $orderCustomer->setFirstName('Store');
            $orderCustomer->setLastName('Buyer');
            $order->setOrderCustomer($orderCustomer);
        }

        return $order;
    }

    private function orderAwaitingPaymentAt(string $handlerIdentifier): OrderEntity
    {
        $state = new StateMachineStateEntity();
        $state->setId('33333333333333333333333333333333');
        $state->setTechnicalName(OrderTransactionStates::STATE_OPEN);

        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setId('44444444444444444444444444444444');
        $paymentMethod->setHandlerIdentifier($handlerIdentifier);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('55555555555555555555555555555555');
        $transaction->setCreatedAt(new \DateTimeImmutable('2026-01-01 10:00:00'));
        $transaction->setStateMachineState($state);
        $transaction->setPaymentMethod($paymentMethod);

        $order = $this->order();
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        return $order;
    }

    /**
     * Builds the event for the core under test: 6.7 takes (SalesChannelContext, OrderEntity),
     * 6.5/6.6 take (Context, OrderEntity, string $salesChannelId, ...) - there the subscriber
     * resolves the context through the request attribute, which these tests then exercise.
     */
    private function event(OrderEntity $order): CheckoutOrderPlacedEvent
    {
        $reflection = new \ReflectionClass(CheckoutOrderPlacedEvent::class);
        $firstParameterType = $reflection->getConstructor()?->getParameters()[0]->getType();
        $arguments = $firstParameterType instanceof \ReflectionNamedType && SalesChannelContext::class === $firstParameterType->getName()
            ? [$this->salesChannelContext(), $order]
            : [$this->frameworkContext, $order, self::SALES_CHANNEL_ID];

        return $reflection->newInstanceArgs($arguments);
    }

    private function salesChannelContext(): SalesChannelContext
    {
        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getToken')->willReturn(self::ROTATED_TOKEN);
        $salesChannelContext->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);
        $salesChannelContext->method('getContext')->willReturn($this->frameworkContext);

        return $salesChannelContext;
    }
}
