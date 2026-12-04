<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Payment;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Provider\PaymentHandlerInterface;

/**
 * A UCP payment handler that stands for a Shopware payment method.
 *
 * Shopware runs a payment after the order exists, through the handler of the order's payment
 * method, so completing a checkout selects that method first. The SDK's `PaymentHandlerInterface`
 * only publishes the handler and matches an instrument; this adds the method the instrument
 * resolves to. A handler that does not implement it cannot be reached by the default
 * `RegisteredHandlerCompletionPayment`.
 *
 * @internal
 */
#[Package('checkout')]
interface ShopwarePaymentHandlerInterface extends PaymentHandlerInterface
{
    /**
     * @return string|null the id of the payment method of the sales channel this handler stands for, null when the channel offers none
     */
    public function paymentMethodId(string $salesChannelId): ?string;
}
