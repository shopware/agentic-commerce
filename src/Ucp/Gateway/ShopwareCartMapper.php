<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Cart\Cart as ShopwareCart;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\LineItem\LineItem as ShopwareLineItem;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Ucp\Sdk\Domain\Cart\AppliedDiscount;
use Ucp\Sdk\Domain\Cart\Cart;
use Ucp\Sdk\Domain\Cart\Discounts;
use Ucp\Sdk\Domain\Common\EmbeddedSession;
use Ucp\Sdk\Domain\Common\Item;
use Ucp\Sdk\Domain\Common\LineItem;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Domain\Common\MinorUnits;
use Ucp\Sdk\Domain\Common\Total;
use Ucp\Sdk\Error\MessageSeverity;

/**
 * Maps a Shopware cart to a UCP cart.
 *
 * Shopware has no discount concept of its own here: a promotion is a line item with a negative
 * unit price. Those lines are kept out of `line_items` -- `subtotal` has `minimum: 0` -- and are
 * reported as a negative `items_discount` total and as `discounts.applied` instead.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareCartMapper
{
    /**
     * @param list<string>|null    $submittedCodes the codes the request carried; null reports the codes
     *                                             the cart holds
     * @param EmbeddedSession|null $embedded       the embedded binding, when the host may load
     *                                             `$continueUrl` embedded
     */
    public function toCart(ShopwareCart $cart, SalesChannelContext $context, ?array $submittedCodes = null, ?string $continueUrl = null, ?EmbeddedSession $embedded = null): Cart
    {
        $currency = $context->getCurrency()->getIsoCode();
        $discounts = $this->discounts($cart, $currency, $submittedCodes);

        return new Cart(
            $cart->getToken() ?: $context->getToken(),
            $this->lineItems($cart, $currency),
            $currency,
            $this->totals($cart, $currency),
            null,
            null,
            null,
            null,
            $discounts,
            null,
            $this->messages($cart, $discounts->codes ?? []),
            continueUrl: $continueUrl,
            embedded: $embedded,
        );
    }

    /**
     * @return list<LineItem>
     */
    private function lineItems(ShopwareCart $cart, string $currency): array
    {
        $lineItems = [];

        foreach ($cart->getLineItems() as $lineItem) {
            if ($this->isDiscountLine($lineItem)) {
                continue;
            }

            $itemId = $lineItem->getReferencedId() ?? $lineItem->getId();
            // Shopware rounds the line total on its own, so it is converted rather than derived
            // from the converted unit price.
            $unitPrice = MinorUnits::fromMajorUnits($lineItem->getPrice()?->getUnitPrice() ?? 0.0, $currency);
            $lineTotal = MinorUnits::fromMajorUnits($lineItem->getPrice()?->getTotalPrice() ?? 0.0, $currency);
            $imageUrl = $lineItem->getCover()?->getUrl();

            $lineItems[] = new LineItem(
                $lineItem->getId(),
                new Item(
                    $itemId,
                    $lineItem->getLabel() ?: $itemId,
                    $unitPrice,
                    null,
                    null,
                    \is_string($imageUrl) && '' !== $imageUrl ? $imageUrl : null,
                ),
                $lineItem->getQuantity(),
                [new Total('subtotal', $lineTotal), new Total('total', $lineTotal)],
            );
        }

        return $lineItems;
    }

    /**
     * `positionPrice` is Shopware's sum over every position, discounts included, so it is already
     * net of the promotion. UCP wants a non-negative `subtotal` and a strictly negative
     * `items_discount` (`exclusiveMaximum: 0`) reported separately, so the discount is added back
     * out of the subtotal and `items_discount` is omitted when nothing was discounted.
     *
     * @return list<Total>
     */
    private function totals(ShopwareCart $cart, string $currency): array
    {
        $itemsDiscount = 0.0;
        foreach ($cart->getLineItems() as $lineItem) {
            if ($this->isDiscountLine($lineItem)) {
                $itemsDiscount += $lineItem->getPrice()?->getTotalPrice() ?? 0.0;
            }
        }

        $tax = 0.0;
        foreach ($cart->getPrice()->getCalculatedTaxes() as $calculatedTax) {
            $tax += $calculatedTax->getTax();
        }

        $totals = [new Total('subtotal', MinorUnits::fromMajorUnits($cart->getPrice()->getPositionPrice() - $itemsDiscount, $currency))];

        $discount = MinorUnits::fromMajorUnits($itemsDiscount, $currency);
        if ($discount < 0) {
            $totals[] = new Total('items_discount', $discount);
        }

        $totals[] = new Total('fulfillment', MinorUnits::fromMajorUnits($cart->getShippingCosts()->getTotalPrice(), $currency));
        $totals[] = new Total('tax', MinorUnits::fromMajorUnits($tax, $currency));
        $totals[] = new Total('total', MinorUnits::fromMajorUnits($cart->getPrice()->getTotalPrice(), $currency));

        return $totals;
    }

    /**
     * @param list<string>|null $submittedCodes
     */
    private function discounts(ShopwareCart $cart, string $currency, ?array $submittedCodes): ?Discounts
    {
        $applied = [];
        $heldCodes = [];

        foreach ($cart->getLineItems() as $lineItem) {
            if (!$this->isDiscountLine($lineItem)) {
                continue;
            }

            $code = $lineItem->getPayloadValue('code');
            $code = \is_string($code) && '' !== $code ? $code : null;
            if (null !== $code) {
                $heldCodes[] = $code;
            }

            // Positive: the schema asks for the discount amount, not its effect on the total,
            // and `items_discount` already carries the sign. A promotion without a code was
            // applied by a merchant rule rather than by the agent, which is what `automatic` means.
            $applied[] = new AppliedDiscount(
                $lineItem->getLabel() ?? $lineItem->getId(),
                MinorUnits::fromMajorUnits(abs($lineItem->getPrice()?->getTotalPrice() ?? 0.0), $currency),
                $code,
                null === $code,
            );
        }

        // A request that cleared the codes is answered with the empty list it sent.
        $codes = $submittedCodes ?? $heldCodes;
        if ([] === $applied && [] === $codes && null === $submittedCodes) {
            return null;
        }

        return new Discounts($codes, $applied);
    }

    /**
     * Shopware's cart errors, as UCP messages. A promotion that applied successfully is itself a
     * persistent notice here, so the level, not the presence of an error, decides the type.
     * A rejected discount code becomes the warning the discount extension names
     * (`DiscountRejection`). Any other error keeps `getMessageKey()` as its code: UCP's codes are
     * freeform strings by specification.
     *
     * @param list<string> $codes the codes reported in `discounts.codes`
     *
     * @return list<Message>
     */
    private function messages(ShopwareCart $cart, array $codes): array
    {
        $messages = [];

        foreach ($cart->getErrors() as $error) {
            $rejection = DiscountRejection::messageFor($error, $codes);
            if (null !== $rejection) {
                $messages[] = $rejection;

                continue;
            }

            $isError = Error::LEVEL_ERROR === $error->getLevel();

            $messages[] = new Message(
                match ($error->getLevel()) {
                    Error::LEVEL_ERROR => MessageType::Error,
                    Error::LEVEL_WARNING => MessageType::Warning,
                    default => MessageType::Info,
                },
                $error->getMessage(),
                $error->getMessageKey(),
                null,
                'plain',
                // Only an error carries a severity, and `recoverable` is the honest one for a
                // cart: the agent can change the line items or the code and retry. A
                // `requires_*` severity would stall a checkout the agent could have fixed itself.
                $isError ? MessageSeverity::Recoverable : null,
            );
        }

        return $messages;
    }

    /**
     * A promotion, a credit or a custom negative line carries a negative unit price.
     */
    private function isDiscountLine(ShopwareLineItem $lineItem): bool
    {
        $unitPrice = $lineItem->getPrice()?->getUnitPrice();

        return null !== $unitPrice && $unitPrice < 0.0;
    }
}
