<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Cart\Cart as ShopwareCart;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Ucp\Sdk\Domain\Cart\AppliedDiscount;
use Ucp\Sdk\Domain\Cart\Discounts;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Common\Buyer;
use Ucp\Sdk\Domain\Common\JsonObject;
use Ucp\Sdk\Domain\Common\Link;
use Ucp\Sdk\Domain\Common\Message;

/**
 * Maps a Shopware cart and the session around it to a UCP checkout.
 *
 * Line items, totals, discounts and cart messages come from `ShopwareCartMapper`, so a cart and
 * the checkout made from it report the same numbers. What a checkout adds is its status, the
 * buyer, the links, the `continue_url` and the `fulfillment` member.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareCheckoutMapper
{
    public function __construct(
        private readonly ShopwareCartMapper $cartMapper,
        private readonly ShopwareOrderMapper $orderMapper,
    ) {
    }

    /**
     * A checkout is ready for completion once it has something to buy, a buyer to register and an
     * address to ship to, and the cart carries no error that blocks the order. Anything missing is
     * a recoverable `field_required` error at the path the platform sends it on, as
     * `shopping/checkout.md` ("Status Values", `incomplete`) describes it.
     *
     * @return array{0: CheckoutStatus, 1: list<Message>}
     */
    public function readiness(ShopwareCart $cart, ?Buyer $buyer, bool $hasAddress): array
    {
        $missing = [];

        if (0 === $cart->getLineItems()->count()) {
            $missing[] = Message::fieldRequired('$.line_items', 'The checkout has no line items.');
        }

        if (null === $buyer || null === $buyer->email || '' === $buyer->email) {
            $missing[] = Message::fieldRequired('$.buyer.email', 'The buyer needs an email address before the checkout can be completed.');
        }

        if (!$hasAddress) {
            $missing[] = Message::fieldRequired('$.fulfillment.methods[0].destinations', 'A shipping address (street_address, postal_code, address_locality, address_country) is needed before the checkout can be completed.');
        }

        if ([] === $missing && !$cart->getErrors()->blockOrder()) {
            return [CheckoutStatus::ReadyForComplete, []];
        }

        return [CheckoutStatus::Incomplete, $missing];
    }

    /**
     * @param list<Link>                $legalLinks
     * @param list<Message>             $messages       reported after the cart's own messages
     * @param list<string>|null         $submittedCodes the discount codes the request carried; null reports the codes the cart holds
     * @param array<string, mixed>|null $fulfillment    the `fulfillment` member, as `ShopwareFulfillmentMapper` writes it
     */
    public function toCheckout(
        ShopwareCart $cart,
        SalesChannelContext $context,
        string $checkoutId,
        CheckoutStatus $status,
        ?Buyer $buyer,
        ?string $continueUrl,
        array $legalLinks,
        array $messages = [],
        ?array $submittedCodes = null,
        ?array $fulfillment = null,
    ): Checkout {
        $ucpCart = $this->cartMapper->toCart($cart, $context, $submittedCodes);
        $extensions = null !== $ucpCart->discounts ? ['discounts' => $this->discounts($ucpCart->discounts)] : [];
        if (null !== $fulfillment) {
            $extensions['fulfillment'] = $fulfillment;
        }

        return new Checkout(
            $checkoutId,
            $status,
            $ucpCart->currency,
            $ucpCart->lineItems,
            $ucpCart->totals,
            $legalLinks,
            $buyer,
            messages: [...$ucpCart->messages, ...$messages],
            continueUrl: $continueUrl,
            extensions: $extensions,
        );
    }

    /**
     * The checkout of a placed order: its lines and totals come from the order, and its status,
     * messages and `continue_url` from how the order's payment stands. `order` is present only once
     * the checkout is completed, as `shopping/checkout/index.md` ("Complete Checkout") has it; an
     * order whose payment is open, failed or awaiting the buyer is not confirmed to the agent.
     *
     * @param list<Link>         $legalLinks
     * @param list<Message>|null $messages   replaces the messages of the payment state
     */
    public function toPlacedOrderCheckout(
        OrderEntity $order,
        string $checkoutId,
        string $currency,
        ?string $continueUrl,
        string $permalinkUrl,
        array $legalLinks,
        CompletionPaymentResult $payment,
        ?array $messages = null,
    ): Checkout {
        return new Checkout(
            $checkoutId,
            $payment->status,
            $currency,
            $this->orderMapper->lineItems($order, $currency),
            $this->orderMapper->totals($order, $currency),
            $legalLinks,
            $this->orderMapper->buyer($order),
            messages: $messages ?? $payment->messages(),
            continueUrl: $payment->continueUrl($continueUrl),
            order: CheckoutStatus::Completed === $payment->status ? ['id' => $order->getId(), 'permalink_url' => $permalinkUrl] : null,
        );
    }

    /**
     * A checkout carries `discounts` in its `extensions` as the wire shape, so this writes the
     * members of `shopping/discount.json` by hand, as the cart codec does for a cart.
     *
     * @return array<string, mixed>|JsonObject
     */
    private function discounts(Discounts $discounts): array|JsonObject
    {
        $wire = [];

        if ([] !== $discounts->codes) {
            $wire['codes'] = $discounts->codes;
        }

        if ([] !== $discounts->applied) {
            $wire['applied'] = array_map(static fn (AppliedDiscount $applied): array => array_filter([
                'code' => $applied->code,
                'title' => $applied->title,
                'amount' => $applied->amount,
                'automatic' => $applied->automatic ? true : null,
            ], static fn (mixed $value): bool => null !== $value), $discounts->applied);
        }

        // An empty list of codes still reports `discounts`, and as an object rather than `[]`.
        return [] === $wire ? JsonObject::empty() : $wire;
    }
}
