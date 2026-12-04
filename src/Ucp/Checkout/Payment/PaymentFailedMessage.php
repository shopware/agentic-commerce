<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout\Payment;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Error\BusinessOutcomeException;
use Ucp\Sdk\Error\MessageSeverity;

/**
 * The `payment_failed` error of `shopping/checkout/index.md` ("Standard Errors"), which the
 * specification asks businesses to mark `recoverable` where the platform can change the payment.
 *
 * @internal
 */
#[Package('checkout')]
final class PaymentFailedMessage
{
    public const CODE = 'payment_failed';

    public static function recoverable(string $content, string $path = '$.payment.instruments[0]'): Message
    {
        return new Message(MessageType::Error, $content, self::CODE, $path, 'plain', MessageSeverity::Recoverable);
    }

    public static function ofRefusal(CompletionPaymentException|BusinessOutcomeException $exception): Message
    {
        if ($exception instanceof CompletionPaymentException && CompletionPaymentException::ORDER_CANNOT_BE_PAID_AGAIN === $exception->getErrorCode()) {
            return new Message(MessageType::Error, $exception->getMessage(), self::CODE, '$.payment.instruments', 'plain', MessageSeverity::Unrecoverable);
        }

        // The refusal concerns the payment method behind the handler, not the content of this instrument.
        if ($exception instanceof CompletionPaymentException && CompletionPaymentException::PAYMENT_METHOD_NOT_CHANGEABLE === $exception->getErrorCode()) {
            return self::recoverable($exception->getMessage(), '$.payment.instruments');
        }

        return self::recoverable($exception->getMessage());
    }

    public static function isUnrecoverable(Message $message): bool
    {
        return MessageSeverity::Unrecoverable === $message->severity;
    }
}
