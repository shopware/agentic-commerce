<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;

/** @internal */
#[Package('checkout')]
interface OrderPaymentGatewayInterface
{
    /**
     * @param string $finishUrl where the buyer lands after a successful payment
     * @param string $errorUrl  where Shopware sends the buyer after a failed payment
     *
     * @return string|null the URL the buyer has to open to finish the payment, null when no redirect is needed
     *
     * @throws \Throwable when the payment handler refuses or fails
     */
    public function pay(string $orderId, SalesChannelContext $context, ?PaymentInstrument $instrument, string $finishUrl, string $errorUrl): ?string;

    /**
     * @throws \Throwable when Shopware does not allow the order's payment to change any more
     */
    public function changePaymentMethod(string $orderId, SalesChannelContext $context): void;
}
