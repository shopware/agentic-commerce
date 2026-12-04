<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AdvertisedPaymentHandlers;
use Ucp\Sdk\Domain\Checkout\PaymentHandlerDescriptor;
use Ucp\Sdk\Provider\PaymentHandlerInterface;

/** @internal */
#[CoversClass(AdvertisedPaymentHandlers::class)]
final class AdvertisedPaymentHandlersTest extends TestCase
{
    use BuildsUcpRequestContext;

    #[Test]
    public function testTheIdsOfEveryHandlerTheProfileAdvertisesAreReturned(): void
    {
        $advertisedHandlers = new AdvertisedPaymentHandlers([
            $this->handler('com.shopware.invoice'),
            $this->handler('com.shopware.prepayment'),
        ]);

        self::assertSame(
            ['com.shopware.invoice', 'com.shopware.prepayment'],
            $advertisedHandlers->ids(self::ucpRequestContext()),
        );
    }

    #[Test]
    public function testAHandlerThatTheChannelDoesNotOfferIsNotAdvertised(): void
    {
        $offered = $this->handler('com.shopware.invoice');
        $advertisedHandlers = new AdvertisedPaymentHandlers([$offered, $this->handler(null)]);

        self::assertSame([$offered], $advertisedHandlers->handlers(self::ucpRequestContext()));
        self::assertSame(['com.shopware.invoice'], $advertisedHandlers->ids(self::ucpRequestContext()));
    }

    #[Test]
    public function testNoHandlerIsAdvertisedWithoutRegisteredHandlers(): void
    {
        self::assertSame([], (new AdvertisedPaymentHandlers([]))->ids(self::ucpRequestContext()));
    }

    private function handler(?string $advertisedId): PaymentHandlerInterface&MockObject
    {
        $handler = $this->createMock(PaymentHandlerInterface::class);
        $handler->method('descriptor')->willReturn(null === $advertisedId ? null : new PaymentHandlerDescriptor($advertisedId, $advertisedId, '2026-08-25'));

        return $handler;
    }
}
