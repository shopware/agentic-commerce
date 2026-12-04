<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Payment;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\PaymentHandlerDescriptor;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Domain\Checkout\PaymentOutcome;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * Stands for one of Shopware's offline payment methods. The agent names the handler, and the payment
 * method of the sales channel that runs the core handler class is resolved on the server.
 *
 * It is published only on a sales channel that offers the method, so `descriptor()` answers null
 * everywhere else and the profile lists exactly the handlers of the channel's payment methods.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareOfflinePaymentHandler implements ShopwarePaymentHandlerInterface
{
    public const INVOICE_ID = 'com.shopware.invoice';
    public const PREPAYMENT_ID = 'com.shopware.prepayment';
    public const CASH_ON_DELIVERY_ID = 'com.shopware.cash_on_delivery';

    private const ID_PREFIX = 'com.shopware.';

    /**
     * @param string $coreHandlerClass the `handlerIdentifier` of the payment method this handler stands for
     */
    public function __construct(
        private readonly string $id,
        private readonly string $coreHandlerClass,
        private readonly SalesChannelPaymentMethods $paymentMethods,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function coreHandlerClass(): string
    {
        return $this->coreHandlerClass;
    }

    public function descriptor(RequestContext $context): ?PaymentHandlerDescriptor
    {
        $salesChannelId = $context->config->tenantId;
        if (null === $salesChannelId || null === $this->paymentMethodId($salesChannelId)) {
            return null;
        }

        $instrumentType = substr($this->id, \strlen(self::ID_PREFIX));

        return new PaymentHandlerDescriptor(
            $this->id,
            $this->id,
            $context->requirePack()->version()->value,
            spec: 'https://developer.shopware.com/ucp/payment-handlers/'.str_replace('_', '-', $instrumentType),
            config: [
                'tokenization' => false,
                'description' => 'Uses the payment method of the sales channel that runs the matching Shopware offline payment handler. No raw credential tokenization is performed.',
            ],
            availableInstruments: [['type' => $instrumentType]],
        );
    }

    public function supports(PaymentInstrument $instrument): bool
    {
        return $instrument->handlerId === $this->id;
    }

    /**
     * Shopware settles an offline method on the order's transaction, after the order exists, and
     * the SDK never calls this: `ShopwareCheckoutGateway` selects the payment method through
     * `paymentMethodId()` and runs Shopware's own payment handling.
     */
    public function process(Checkout $checkout, PaymentInstrument $instrument, RequestContext $context): PaymentOutcome
    {
        throw new \LogicException(\sprintf('The payment handler "%s" is paid through the Shopware order, not through process().', $this->id));
    }

    public function paymentMethodId(string $salesChannelId): ?string
    {
        return $this->paymentMethods->idForHandler($this->coreHandlerClass, $salesChannelId);
    }
}
