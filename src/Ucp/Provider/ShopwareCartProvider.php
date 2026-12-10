<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Provider;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCartGateway;
use Swag\AgenticCommerce\Ucp\SalesChannel\ContextTokenGenerator;
use Swag\AgenticCommerce\Ucp\SalesChannel\LocalePreference;
use Ucp\Sdk\Domain\Cart\Cart;
use Ucp\Sdk\Domain\Cart\CartCreateCommand;
use Ucp\Sdk\Domain\Cart\CartReference;
use Ucp\Sdk\Domain\Cart\CartUpdateCommand;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\CartProviderInterface;

/**
 * A cart is a Shopware cart under its own context token, which is also its UCP id.
 *
 * Discount codes are applied here, as promotion line items, because that is what makes Shopware
 * recalculate the totals, and the cart reports them; the SDK keeps discounts a cart already
 * carries, so the plugin has no discount provider. An empty `discounts.codes` clears the codes; a
 * request without it keeps them, and the SDK then passes null.
 *
 * A Shopware 4xx thrown on the way reaches the SDK as `ShopwareRequestRejectedException`, under
 * the UCP code for its status.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareCartProvider implements CartProviderInterface
{
    public function __construct(
        private readonly ShopwareCartGateway $gateway,
        private readonly ContextTokenGenerator $contextTokenGenerator,
    ) {
    }

    public function create(CartCreateCommand $command, RequestContext $context): Cart
    {
        return ShopwareRequestRejectedException::guard(fn (): Cart => $this->gateway->createCart($this->contextTokenGenerator->generate(), $command->lineItems, $command->discountCodes, $context, LocalePreference::fromContext($command->context)));
    }

    public function get(CartReference $reference, RequestContext $context): Cart
    {
        return ShopwareRequestRejectedException::guard(fn (): Cart => $this->gateway->getCart($reference->id, $context));
    }

    public function update(string $id, CartUpdateCommand $command, RequestContext $context): Cart
    {
        return ShopwareRequestRejectedException::guard(fn (): Cart => $this->gateway->updateCart($id, $command->lineItems, $command->discountCodes, $context, LocalePreference::fromContext($command->context)));
    }

    public function cancel(CartReference $reference, RequestContext $context): Cart
    {
        return ShopwareRequestRejectedException::guard(fn (): Cart => $this->gateway->cancelCart($reference->id, $context));
    }
}
