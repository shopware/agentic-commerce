<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AdvertisedPaymentHandlers;
use Ucp\Sdk\Domain\Checkout\PaymentHandlerDescriptor;
use Ucp\Sdk\Provider\PaymentHandlerInterface;

/**
 * Registered payment handlers that advertise the given ids.
 *
 * @phpstan-require-extends TestCase
 *
 * @internal
 */
trait BuildsAdvertisedPaymentHandlers
{
    private function advertisedHandlers(string ...$handlerIds): AdvertisedPaymentHandlers
    {
        return new AdvertisedPaymentHandlers(array_map(function (string $handlerId): PaymentHandlerInterface {
            $handler = $this->createMock(PaymentHandlerInterface::class);
            $handler->method('descriptor')->willReturn(new PaymentHandlerDescriptor($handlerId, $handlerId, '2026-08-25'));

            return $handler;
        }, array_values($handlerIds)));
    }
}
