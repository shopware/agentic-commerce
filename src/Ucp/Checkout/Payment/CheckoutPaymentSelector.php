<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout\Payment;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Error\BusinessOutcomeException;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * Checks the instrument of a checkout request against the profile, and switches the payment method of the
 * context to the one the instrument names.
 *
 * @internal
 */
#[Package('checkout')]
final class CheckoutPaymentSelector
{
    public function __construct(
        private readonly CompletionPaymentGate $gate,
        private readonly AbstractCompletionPaymentApplier $applier,
        private readonly PlacedOrderPaymentMethodGate $placedOrderGate,
    ) {
    }

    public function refusal(?PaymentInstrument $instrument, RequestContext $requestContext): ?Message
    {
        return $this->gate->refusal($instrument?->handlerId, $requestContext);
    }

    public function refusalForPlacedOrder(?PaymentInstrument $instrument, SalesChannelContext $context, RequestContext $requestContext): ?Message
    {
        if (null === $instrument) {
            return PaymentFailedMessage::recoverable('Send the payment instrument to pay the order again.', '$.payment.instruments');
        }

        $paymentRefusal = $this->refusal($instrument, $requestContext);
        if (null !== $paymentRefusal) {
            return $paymentRefusal;
        }

        try {
            $appliedContext = $this->applier->apply($instrument, $context, $requestContext);
            $this->placedOrderGate->assertAllowed($appliedContext->getPaymentMethod(), $appliedContext->getSalesChannelId(), $requestContext);
        } catch (CompletionPaymentException|BusinessOutcomeException $exception) {
            return PaymentFailedMessage::ofRefusal($exception);
        }

        return null;
    }

    public function select(PaymentInstrument $instrument, SalesChannelContext $context, RequestContext $requestContext): SalesChannelContext|Message
    {
        $paymentRefusal = $this->refusal($instrument, $requestContext);
        if (null !== $paymentRefusal) {
            return $paymentRefusal;
        }

        try {
            return $this->applier->apply($instrument, $context, $requestContext);
        } catch (CompletionPaymentException|BusinessOutcomeException $exception) {
            return PaymentFailedMessage::recoverable($exception->getMessage());
        }
    }
}
