<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Payment;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Provider\PaymentHandlerInterface;

/**
 * A UCP payment handler that stands for a Shopware payment method.
 *
 * Shopware runs a payment after the order exists, through the handler of the order's payment
 * method, so completing a checkout selects that method first. The SDK's `PaymentHandlerInterface`
 * only publishes the handler; this adds the match against an instrument and the method the
 * instrument resolves to. A handler that does not implement it cannot be reached by the default
 * `RegisteredHandlerCompletionPayment`.
 *
 * Implement it to let agents pay with the payment method of your extension. Autoconfiguration tags
 * the service as an SDK payment handler, so it is published in the profile and the default applier
 * switches to the method `paymentMethodId()` returns. The plugin never calls `process()`: the
 * payment runs through the Shopware payment handler of the order's payment method.
 *
 * @see docs/completion-payment.md
 */
#[Package('checkout')]
interface ShopwarePaymentHandlerInterface extends PaymentHandlerInterface
{
    /**
     * Whether the instrument names this handler. Declared here because the SDK moves `supports()`
     * from `PaymentHandlerInterface` to its optional `PaymentProcessorInterface`, which a Shopware
     * payment handler has no reason to implement.
     */
    public function supports(PaymentInstrument $instrument): bool;

    /**
     * @return string|null the id of the payment method of the sales channel this handler stands for, null when the channel offers none
     */
    public function paymentMethodId(string $salesChannelId): ?string;
}
