<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Common\Buyer;
use Ucp\Sdk\Domain\Common\Item;
use Ucp\Sdk\Domain\Common\LineItem;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Domain\Common\MinorUnits;
use Ucp\Sdk\Domain\Common\Total;
use Ucp\Sdk\Domain\Order\Order;
use Ucp\Sdk\Domain\Order\OrderAdjustment;
use Ucp\Sdk\Domain\Order\OrderLineItem;
use Ucp\Sdk\Domain\Order\OrderQuantity;
use Ucp\Sdk\Enum\OrderAdjustmentStatus;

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
     * The order as `get_order` and the order webhook report it (`shopping/order.json`).
     *
     * Shopware records no shipment per line, so every line reports nothing fulfilled and the
     * fulfillment has no expectations or events, as the 0.0.x order view did.
     */
    public function toOrder(OrderEntity $order, string $checkoutId, string $permalinkUrl, string $currency): Order
    {
        return new Order(
            id: $order->getId(),
            checkoutId: $checkoutId,
            permalinkUrl: $permalinkUrl,
            currency: $currency,
            lineItems: array_map(
                static fn (LineItem $lineItem): OrderLineItem => new OrderLineItem(
                    (string) $lineItem->id,
                    $lineItem->item,
                    new OrderQuantity($lineItem->quantity, $lineItem->quantity, 0),
                    $lineItem->totals,
                ),
                $this->lineItems($order, $currency),
            ),
            totals: $this->totals($order, $currency),
            adjustments: $this->adjustments($order),
            messages: $this->messages($order),
        );
    }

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

    /**
     * @return list<Message>
     */
    private function messages(OrderEntity $order): array
    {
        $message = match ($order->getStateMachineState()?->getTechnicalName()) {
            OrderStates::STATE_OPEN => ['order_open', 'The order is open.'],
            OrderStates::STATE_IN_PROGRESS => ['order_in_progress', 'The merchant is processing this order.'],
            OrderStates::STATE_COMPLETED => ['order_completed', 'The merchant completed this order.'],
            default => null,
        };

        return null === $message ? [] : [new Message(MessageType::Info, $message[1], $message[0])];
    }

    /**
     * A cancelled order reports its cancellation, the one post-order event Shopware's order state
     * states (`types/adjustment.json`).
     *
     * @return list<OrderAdjustment>
     */
    private function adjustments(OrderEntity $order): array
    {
        if (OrderStates::STATE_CANCELLED !== $order->getStateMachineState()?->getTechnicalName()) {
            return [];
        }

        $occurredAt = $order->getUpdatedAt() ?? $order->getCreatedAt();
        if (null === $occurredAt) {
            return [];
        }

        return [new OrderAdjustment($order->getId().'-cancellation', 'cancellation', $occurredAt->format(\DATE_ATOM), OrderAdjustmentStatus::Completed)];
    }

    private function isDiscountLine(OrderLineItemEntity $lineItem): bool
    {
        $unitPrice = $lineItem->getPrice()?->getUnitPrice();

        return null !== $unitPrice && $unitPrice < 0.0;
    }
}
