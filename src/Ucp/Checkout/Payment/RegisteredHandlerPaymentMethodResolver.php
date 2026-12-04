<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout\Payment;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Payment\SalesChannelPaymentMethods;
use Swag\AgenticCommerce\Ucp\Payment\ShopwarePaymentHandlerInterface;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Provider\PaymentHandlerInterface;

/**
 * Reads the payment method the registered handler of an instrument resolves, without switching anything.
 * An empty or unavailable method is refused, never replaced by the sales channel default.
 *
 * @internal
 */
#[Package('checkout')]
final class RegisteredHandlerPaymentMethodResolver
{
    /**
     * @param iterable<PaymentHandlerInterface> $handlers
     */
    public function __construct(
        private readonly iterable $handlers,
        private readonly SalesChannelPaymentMethods $paymentMethods,
    ) {
    }

    /**
     * @return string the id of the payment method that the buyer of the context may use
     *
     * @throws CompletionPaymentException when no handler that stands for a Shopware payment method accepts the instrument, or its payment method is not available
     */
    public function resolve(?PaymentInstrument $instrument, SalesChannelContext $context): string
    {
        $paymentHandler = null === $instrument ? null : $this->handlerFor($instrument);
        if (null === $instrument || null === $paymentHandler) {
            throw CompletionPaymentException::handlerNotRegistered($instrument?->handlerId);
        }

        $paymentMethodId = $paymentHandler->paymentMethodId($context->getSalesChannelId());
        if (null === $paymentMethodId || !Uuid::isValid($paymentMethodId) || !$this->paymentMethods->isAvailable($paymentMethodId, $context)) {
            throw CompletionPaymentException::paymentMethodUnavailable($instrument->handlerId);
        }

        return $paymentMethodId;
    }

    private function handlerFor(PaymentInstrument $instrument): ?ShopwarePaymentHandlerInterface
    {
        foreach ($this->handlers as $handler) {
            if ($handler instanceof ShopwarePaymentHandlerInterface && $handler->supports($instrument)) {
                return $handler;
            }
        }

        return null;
    }
}
