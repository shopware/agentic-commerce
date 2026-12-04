<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentException;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\PaymentFailedMessage;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Error\BusinessOutcomeException;
use Ucp\Sdk\Error\MessageSeverity;

/** @internal */
final class CompletionPaymentExceptionTest extends TestCase
{
    #[Test]
    public function testItBuildsPaymentMethodUnavailableException(): void
    {
        $exception = CompletionPaymentException::paymentMethodUnavailable('com.shopware.invoice');

        self::assertSame(CompletionPaymentException::PAYMENT_METHOD_UNAVAILABLE, $exception->getErrorCode());
        self::assertSame('The payment handler "com.shopware.invoice" has no payment method that is available to this checkout.', $exception->getMessage());
        self::assertSame(['handlerId' => 'com.shopware.invoice'], $exception->getParameters());
    }

    #[Test]
    public function testItBuildsHandlerNotRegisteredException(): void
    {
        $exception = CompletionPaymentException::handlerNotRegistered('com.example.unknown');

        self::assertSame(CompletionPaymentException::HANDLER_NOT_REGISTERED, $exception->getErrorCode());
        self::assertSame('No payment handler "com.example.unknown" is registered.', $exception->getMessage());
        self::assertSame(['handlerId' => 'com.example.unknown'], $exception->getParameters());
    }

    #[Test]
    public function testItBuildsHandlerNotRegisteredExceptionForACheckoutWithoutInstrument(): void
    {
        $exception = CompletionPaymentException::handlerNotRegistered(null);

        self::assertSame(CompletionPaymentException::HANDLER_NOT_REGISTERED, $exception->getErrorCode());
        self::assertSame('The checkout carries no payment instrument, so no payment handler applies.', $exception->getMessage());
    }

    #[Test]
    public function testItBuildsPaymentFailedException(): void
    {
        $exception = CompletionPaymentException::paymentFailed('CHECKOUT__ASYNC_PAYMENT_PROCESS_INTERRUPTED');

        self::assertSame(CompletionPaymentException::PAYMENT_FAILED, $exception->getErrorCode());
        self::assertSame('Shopware answered the payment with its error redirect, error code "CHECKOUT__ASYNC_PAYMENT_PROCESS_INTERRUPTED".', $exception->getMessage());
        self::assertSame(['errorCode' => 'CHECKOUT__ASYNC_PAYMENT_PROCESS_INTERRUPTED'], $exception->getParameters());
    }

    #[Test]
    public function testItBuildsPaymentMethodChangesTotalException(): void
    {
        $exception = CompletionPaymentException::paymentMethodChangesTotal();

        self::assertSame(CompletionPaymentException::PAYMENT_METHOD_CHANGES_TOTAL, $exception->getErrorCode());
        self::assertStringContainsString('Update the checkout with this instrument first', $exception->getMessage());
    }

    #[Test]
    public function testItBuildsPaymentMethodNotChangeableException(): void
    {
        $exception = CompletionPaymentException::paymentMethodNotChangeable();

        self::assertSame(CompletionPaymentException::PAYMENT_METHOD_NOT_CHANGEABLE, $exception->getErrorCode());
        self::assertSame('This payment method cannot pay an order that is already placed.', $exception->getMessage());
    }

    #[Test]
    public function testItBuildsOrderCannotBePaidAgainException(): void
    {
        $exception = CompletionPaymentException::orderCannotBePaidAgain();

        self::assertSame(CompletionPaymentException::ORDER_CANNOT_BE_PAID_AGAIN, $exception->getErrorCode());
        self::assertStringContainsString('the shop has to settle it with the buyer', $exception->getMessage());
    }

    #[Test]
    public function testTheMessageOfARefusalIsARecoverablePaymentFailure(): void
    {
        $message = PaymentFailedMessage::recoverable('Refused.');

        self::assertSame(MessageType::Error, $message->type);
        self::assertSame('Refused.', $message->content);
        self::assertSame(MessageSeverity::Recoverable, $message->severity);
        self::assertSame('payment_failed', $message->code);
        self::assertSame('$.payment.instruments[0]', $message->path);
        self::assertSame('$.payment.instruments', PaymentFailedMessage::recoverable('Refused.', '$.payment.instruments')->path);
    }

    #[Test]
    public function testTheMessageOfAnExceptionPointsAtTheInstrumentUnlessItsPaymentMethodCannotPayAPlacedOrder(): void
    {
        self::assertSame(
            '$.payment.instruments[0]',
            PaymentFailedMessage::ofRefusal(CompletionPaymentException::paymentMethodUnavailable('com.shopware.invoice'))->path,
        );
        self::assertSame('$.payment.instruments[0]', PaymentFailedMessage::ofRefusal(new BusinessOutcomeException('payment_failed', 'Refused.'))->path);
        self::assertSame('Refused.', PaymentFailedMessage::ofRefusal(new BusinessOutcomeException('payment_failed', 'Refused.'))->content);
        self::assertSame(
            '$.payment.instruments',
            PaymentFailedMessage::ofRefusal(CompletionPaymentException::paymentMethodNotChangeable())->path,
        );
    }

    #[Test]
    public function testTheMessageOfAnOrderThatCannotBePaidAgainIsAnUnrecoverablePaymentFailure(): void
    {
        $exception = CompletionPaymentException::orderCannotBePaidAgain();

        $message = PaymentFailedMessage::ofRefusal($exception);

        self::assertSame(MessageType::Error, $message->type);
        self::assertSame($exception->getMessage(), $message->content);
        self::assertSame(MessageSeverity::Unrecoverable, $message->severity);
        self::assertTrue(PaymentFailedMessage::isUnrecoverable($message));
        self::assertSame('payment_failed', $message->code);
        self::assertSame('$.payment.instruments', $message->path);
    }
}
