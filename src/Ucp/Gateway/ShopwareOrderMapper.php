<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Common\Buyer;
use Ucp\Sdk\Domain\Common\Item;
use Ucp\Sdk\Domain\Common\LineItem;
use Ucp\Sdk\Domain\Common\MinorUnits;
use Ucp\Sdk\Domain\Common\Total;

/**
 * Maps the parts of a placed Shopware order that a checkout and an order share to UCP types.
 *
 * It reports them the way `ShopwareCartMapper` reports a cart, so a checkout shows the same
 * numbers before and after it is completed. A promotion is a line with a negative unit price and
 * is reported as a negative `items_discount` total instead of as a line item.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareOrderMapper
{
    /**
     * @return list<LineItem>
     */
    public function lineItems(OrderEntity $order, string $currency): array
    {
        $lineItems = [];

        foreach ($order->getLineItems() ?? [] as $lineItem) {
            if ($this->isDiscountLine($lineItem)) {
                continue;
            }

            $itemId = $lineItem->getReferencedId() ?? $lineItem->getIdentifier();
            $lineTotal = MinorUnits::fromMajorUnits($lineItem->getPrice()?->getTotalPrice() ?? 0.0, $currency);
            $imageUrl = $lineItem->getCover()?->getUrl();

            $lineItems[] = new LineItem(
                $lineItem->getId(),
                new Item(
                    $itemId,
                    $lineItem->getLabel(),
                    MinorUnits::fromMajorUnits($lineItem->getPrice()?->getUnitPrice() ?? 0.0, $currency),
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
     * @return list<Total>
     */
    public function totals(OrderEntity $order, string $currency): array
    {
        $itemsDiscount = 0.0;
        foreach ($order->getLineItems() ?? [] as $lineItem) {
            if ($this->isDiscountLine($lineItem)) {
                $itemsDiscount += $lineItem->getPrice()?->getTotalPrice() ?? 0.0;
            }
        }

        $tax = 0.0;
        foreach ($order->getPrice()->getCalculatedTaxes() as $calculatedTax) {
            $tax += $calculatedTax->getTax();
        }

        $totals = [new Total('subtotal', MinorUnits::fromMajorUnits($order->getPrice()->getPositionPrice() - $itemsDiscount, $currency))];

        $discount = MinorUnits::fromMajorUnits($itemsDiscount, $currency);
        if ($discount < 0) {
            $totals[] = new Total('items_discount', $discount);
        }

        $totals[] = new Total('fulfillment', MinorUnits::fromMajorUnits($order->getShippingCosts()->getTotalPrice(), $currency));
        $totals[] = new Total('tax', MinorUnits::fromMajorUnits($tax, $currency));
        $totals[] = new Total('total', MinorUnits::fromMajorUnits($order->getPrice()->getTotalPrice(), $currency));

        return $totals;
    }

    public function buyer(OrderEntity $order): ?Buyer
    {
        $orderCustomer = $order->getOrderCustomer();
        if (null === $orderCustomer) {
            return null;
        }

        return new Buyer(
            email: $orderCustomer->getEmail(),
            firstName: $orderCustomer->getFirstName(),
            lastName: $orderCustomer->getLastName(),
            phoneNumber: $order->getBillingAddress()?->getPhoneNumber(),
        );
    }

    private function isDiscountLine(OrderLineItemEntity $lineItem): bool
    {
        $unitPrice = $lineItem->getPrice()?->getUnitPrice();

        return null !== $unitPrice && $unitPrice < 0.0;
    }
}
