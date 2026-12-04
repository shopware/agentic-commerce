<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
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
        $persister->method('load')->willReturnCallback(fn (): array => $this->saved);
        $persister->method('save')->willReturnCallback(function (string $token, array $parameters): void {
            $this->saved = array_replace_recursive($this->saved, $parameters);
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
}
