<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AdvertisedPaymentHandlers;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentGate;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Error\MessageSeverity;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\PaymentHandlerInterface;

/** @internal */
#[CoversClass(CompletionPaymentGate::class)]
final class CompletionPaymentGateTest extends TestCase
{
    use BuildsAdvertisedPaymentHandlers;
    use BuildsUcpRequestContext;

    private const ADVERTISED_HANDLER_ID = 'com.shopware.invoice';

    private const TENANT_IDENTIFIER = 'sales-channel-1';

    #[Test]
    public function testAnEntryPointWithoutInstrumentIsRefusedWithoutAskingAnyHandler(): void
    {
        $handler = $this->createMock(PaymentHandlerInterface::class);
        $handler->expects(static::never())->method('descriptor');
        $gate = new CompletionPaymentGate(new AdvertisedPaymentHandlers([$handler]));

        $refusal = $gate->refusal(null, $this->requestContext());

        self::assertNotNull($refusal);
        self::assertSame(MessageType::Error, $refusal->type);
        self::assertSame('Completing a checkout needs a payment instrument, and this entry point carries none.', $refusal->content);
        self::assertSame(MessageSeverity::Recoverable, $refusal->severity);
        self::assertSame('payment_failed', $refusal->code);
        self::assertSame('$.payment.instruments', $refusal->path);
    }

    #[Test]
    public function testAHandlerTheProfileDoesNotAdvertiseIsRefused(): void
    {
        $refusal = $this->gateAdvertising(self::ADVERTISED_HANDLER_ID)->refusal('com.example.deactivated', $this->requestContext());

        self::assertNotNull($refusal);
        self::assertSame('The payment handler "com.example.deactivated" is not one this business advertises.', $refusal->content);
        self::assertSame(MessageSeverity::Recoverable, $refusal->severity);
        self::assertSame('payment_failed', $refusal->code);
        self::assertSame('$.payment.instruments[0].handler_id', $refusal->path);
    }

    #[Test]
    public function testAProfileAdvertisingNoHandlerRefusesEveryInstrument(): void
    {
        $refusal = $this->gateAdvertising()->refusal(self::ADVERTISED_HANDLER_ID, $this->requestContext());

        self::assertSame('payment_failed', $refusal?->code);
    }

    #[Test]
    public function testAnInstrumentNamingAnAdvertisedHandlerPasses(): void
    {
        self::assertNull($this->gateAdvertising(self::ADVERTISED_HANDLER_ID)->refusal(self::ADVERTISED_HANDLER_ID, $this->requestContext()));
    }

    #[Test]
    public function testAHandlerTheProfileDoesNotAdvertiseIsLoggedWithTheAdvertisedHandlersAndTheTenant(): void
    {
        $logger = new CollectingLogger();
        $gate = $this->gateAdvertisingWithLogger($logger, self::ADVERTISED_HANDLER_ID);

        $gate->refusal('com.example.deactivated', $this->requestContext());

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame(
            [
                'handler_id' => 'com.example.deactivated',
                'advertised_handler_ids' => [self::ADVERTISED_HANDLER_ID],
                'tenant_id' => self::TENANT_IDENTIFIER,
            ],
            $logger->records[0]['context'],
        );
    }

    #[Test]
    public function testAPassingInstrumentLogsNothing(): void
    {
        $logger = new CollectingLogger();
        $gate = $this->gateAdvertisingWithLogger($logger, self::ADVERTISED_HANDLER_ID);

        $gate->refusal(self::ADVERTISED_HANDLER_ID, $this->requestContext());

        self::assertSame([], $logger->records);
    }

    private function gateAdvertising(string ...$handlerIds): CompletionPaymentGate
    {
        return new CompletionPaymentGate($this->advertisedHandlers(...$handlerIds));
    }

    private function gateAdvertisingWithLogger(LoggerInterface $logger, string ...$handlerIds): CompletionPaymentGate
    {
        return new CompletionPaymentGate($this->advertisedHandlers(...$handlerIds), $logger);
    }

    private function requestContext(): RequestContext
    {
        return self::ucpRequestContext(self::TENANT_IDENTIFIER);
    }
}
