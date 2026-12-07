<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Ucp\Sdk\Domain\Common\Buyer;

/** @internal */
#[CoversClass(CheckoutSessionStore::class)]
final class CheckoutSessionStoreTest extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $saved = [];

    private CheckoutSessionStore $store;

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->method('load')->willReturnCallback(fn (string $token): array => $this->saved[$token] ?? []);
        $persister->method('save')->willReturnCallback(function (string $token, array $parameters): void {
            $this->saved[$token] = array_replace_recursive($this->saved[$token] ?? [], $parameters);
        });
        $this->store = new CheckoutSessionStore($persister);

        $this->context = $this->createMock(SalesChannelContext::class);
        $this->context->method('getToken')->willReturn('context-token');
        $this->context->method('getSalesChannelId')->willReturn('sales-channel-id');
    }

    #[Test]
    public function testASavedSessionReturnsTheBuyerAndIsNotCanceled(): void
    {
        $this->store->saveSession($this->context, false, new Buyer('Ada', 'Lovelace', 'ada@example.com', '+49 1234'), null, null);

        $metadata = $this->store->load('context-token', 'sales-channel-id');

        self::assertEquals(new Buyer('Ada', 'Lovelace', 'ada@example.com', '+49 1234'), $this->store->buyer($metadata));
        self::assertFalse($this->store->isCanceled($metadata));
        self::assertSame('context-token', $this->store->storedContextToken($metadata));
    }

    #[Test]
    public function testASessionSavedAsCanceledIsCanceled(): void
    {
        $this->store->saveSession($this->context, true, null, null, null);

        self::assertTrue($this->store->isCanceled($this->store->load('context-token', 'sales-channel-id')));
    }

    #[Test]
    public function testASecondSessionWithoutABuyerClearsTheStoredBuyer(): void
    {
        $this->store->saveSession($this->context, false, new Buyer(email: 'ada@example.com', phoneNumber: '+49 1234'), null, null);
        $this->store->saveSession($this->context, false, null, null, null);

        self::assertNull($this->store->buyer($this->store->load('context-token', 'sales-channel-id')));
    }

    #[Test]
    public function testASecondBuyerReplacesEveryFieldOfTheFirst(): void
    {
        $this->store->saveSession($this->context, false, new Buyer('Ada', 'Lovelace', 'ada@example.com', '+49 1234'), null, null);
        $this->store->saveSession($this->context, false, new Buyer(email: 'grace@example.com'), null, null);

        self::assertEquals(new Buyer(email: 'grace@example.com'), $this->store->buyer($this->store->load('context-token', 'sales-channel-id')));
    }

    #[Test]
    public function testAnAddressIsKeptUntilANewOneReplacesIt(): void
    {
        $address = ['street' => '1 Test Street', 'zipcode' => 'SW1A 1AA', 'city' => 'London', 'countryCode' => 'GB'];
        $this->store->saveSession($this->context, false, null, $address, $address);
        $this->store->saveSession($this->context, false, null, null, null);

        $metadata = $this->store->load('context-token', 'sales-channel-id');

        self::assertSame($address, $this->store->guestAddress($metadata));
        self::assertSame($address, $this->store->guestShippingAddress($metadata));
    }

    #[Test]
    public function testASessionOfARotatedTokenIsAlsoSavedUnderTheCheckoutId(): void
    {
        $this->store->saveSession($this->context, false, new Buyer(email: 'ada@example.com'), null, null, 'checkout-id');

        $underCheckoutId = $this->store->load('checkout-id', 'sales-channel-id');

        self::assertSame('ada@example.com', $this->store->buyer($underCheckoutId)?->email);
        self::assertSame('context-token', $this->store->storedContextToken($underCheckoutId));
        self::assertSame('context-token', $this->store->contextToken($underCheckoutId, 'checkout-id'));
    }

    #[Test]
    public function testASessionOfTheCheckoutIdItselfIsSavedOnce(): void
    {
        $this->store->saveSession($this->context, false, null, null, null, 'context-token');

        self::assertSame(['context-token'], array_keys($this->saved));
    }

    #[Test]
    public function testAPlacedOrderIsSavedWithItsPaymentUnderBothTokens(): void
    {
        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setDeepLinkCode('deep-link-code');
        $address = ['street' => '1 Test Street', 'zipcode' => 'SW1A 1AA', 'city' => 'London'];

        $this->store->savePlacedOrder('checkout-id', $this->context, new Buyer(email: 'ada@example.com'), $address, null, $order, CompletionPaymentResult::awaitsBuyer('https://psp.example/pay/1'));

        foreach (['context-token', 'checkout-id'] as $token) {
            $metadata = $this->store->load($token, 'sales-channel-id');
            self::assertSame('requires_escalation', $metadata['status']);
            self::assertSame('order-1', $metadata['orderId']);
            self::assertSame('deep-link-code', $metadata['orderDeepLinkCode']);
            self::assertSame('https://psp.example/pay/1', $metadata[CompletionPaymentResult::SESSION_REDIRECT_URL_KEY]);
            self::assertSame($address, $this->store->guestAddress($metadata));
            self::assertSame('context-token', $this->store->storedContextToken($metadata));
        }
    }

    #[Test]
    public function testThePlatformThatCreatedTheCheckoutIsKeptByEveryLaterSave(): void
    {
        $platform = new OrderPlatform('platform-scope', 'https://platform.example/webhooks', 'https://shop.example');
        $this->store->saveSession($this->context, false, null, null, null, platform: $platform);

        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setDeepLinkCode('deep-link-code');

        $this->store->saveSession($this->context, false, new Buyer(email: 'ada@example.com'), null, null);
        $this->store->savePlacedOrder('context-token', $this->context, null, null, null, $order, CompletionPaymentResult::inProgress());

        self::assertEquals($platform, $this->store->platform($this->store->load('context-token', 'sales-channel-id')));
    }

    #[Test]
    public function testAPlatformWithoutAWebhookUrlIsKeptWithoutOne(): void
    {
        $this->store->saveSession($this->context, false, null, null, null, platform: new OrderPlatform('platform-scope', null, 'https://shop.example'));

        self::assertEquals(
            new OrderPlatform('platform-scope', null, 'https://shop.example'),
            $this->store->platform($this->store->load('context-token', 'sales-channel-id')),
        );
    }

    #[Test]
    public function testASessionSavedBeforeThePlatformWasRecordedHasNone(): void
    {
        $this->store->saveSession($this->context, false, null, null, null);

        self::assertNull($this->store->platform($this->store->load('context-token', 'sales-channel-id')));
    }

    #[Test]
    public function testAStoredPlatformWithoutAScopeIsNone(): void
    {
        self::assertNull($this->store->platform(['platform' => ['scope' => '', 'webhookUrl' => null, 'businessBaseUri' => 'https://shop.example']]));
    }
}
