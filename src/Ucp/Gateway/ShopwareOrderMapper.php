<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Common\Address;
use Ucp\Sdk\Domain\Common\Buyer;
use Ucp\Sdk\Domain\Common\Item;
use Ucp\Sdk\Domain\Common\LineItem;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Domain\Common\MinorUnits;
use Ucp\Sdk\Domain\Common\Total;
use Ucp\Sdk\Domain\Order\Order;
use Ucp\Sdk\Domain\Order\OrderAdjustment;
use Ucp\Sdk\Domain\Order\OrderExpectation;
use Ucp\Sdk\Domain\Order\OrderFulfillmentEvent;
use Ucp\Sdk\Domain\Order\OrderLineItem;
use Ucp\Sdk\Domain\Order\OrderLineQuantity;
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
     * The fulfillment comes from the order's deliveries (`shopping/order/index.md` "Fulfillment"):
     * each delivery that is not cancelled is an expectation, a delivery Shopware reports as
     * shipped counts its positions as fulfilled, and a shipment the shop can date and track is a
     * `shipped` event. `$shippedAt` holds, per delivery id, when the delivery last entered
     * `shipped` (`ShopwareOrderDeliveryHistory`).
     *
     * @param array<string, \DateTimeInterface> $shippedAt
     */
    public function toOrder(OrderEntity $order, string $checkoutId, string $permalinkUrl, string $currency, array $shippedAt): Order
    {
        $lineItems = $this->lineItems($order, $currency);
        $reported = array_fill_keys(array_map(static fn (LineItem $lineItem): string => (string) $lineItem->id, $lineItems), true);
        $deliveries = $this->deliveries($order);

        $fulfilled = [];
        foreach ($deliveries as $delivery) {
            if ($this->isShipped($delivery, $shippedAt)) {
                foreach ($this->positions($delivery, $reported) as $position) {
                    $fulfilled[$position->lineItemId] = ($fulfilled[$position->lineItemId] ?? 0) + $position->quantity;
                }
            }
        }

        return new Order(
            id: $order->getId(),
            checkoutId: $checkoutId,
            permalinkUrl: $permalinkUrl,
            currency: $currency,
            lineItems: array_map(
                static fn (LineItem $lineItem): OrderLineItem => new OrderLineItem(
                    (string) $lineItem->id,
                    $lineItem->item,
                    new OrderQuantity($lineItem->quantity, $lineItem->quantity, min($lineItem->quantity, $fulfilled[(string) $lineItem->id] ?? 0)),
                    $lineItem->totals,
                ),
                $lineItems,
            ),
            totals: $this->totals($order, $currency),
            expectations: $this->expectations($deliveries, $reported),
            events: $this->events($deliveries, $reported, $shippedAt),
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

        return [new OrderAdjustment(
            $order->getId().'-cancellation',
            'cancellation',
            $occurredAt->format(\DATE_ATOM),
            OrderAdjustmentStatus::Completed,
            description: 'The merchant cancelled this order.',
        )];
    }

    /**
     * The order's deliveries in the order Shopware created them, by id where they share a creation
     * time, so the expectations keep their order between two reads. The delivery `position` field
     * is not available on every supported Shopware version.
     *
     * @return list<OrderDeliveryEntity>
     */
    private function deliveries(OrderEntity $order): array
    {
        $deliveries = array_values($order->getDeliveries()?->getElements() ?? []);
        usort($deliveries, static fn (OrderDeliveryEntity $a, OrderDeliveryEntity $b): int => [$a->getCreatedAt(), $a->getId()] <=> [$b->getCreatedAt(), $b->getId()]);

        return $deliveries;
    }

    /**
     * Whether everything in the delivery has shipped. `shipped` says so. A returned delivery says
     * so only when it entered `shipped` before, because Shopware also returns a delivery that
     * shipped only in part. `shipped_partially` does not say which positions shipped, so it
     * counts nothing.
     *
     * @param array<string, \DateTimeInterface> $shippedAt
     */
    private function isShipped(OrderDeliveryEntity $delivery, array $shippedAt): bool
    {
        return match ($delivery->getStateMachineState()?->getTechnicalName()) {
            OrderDeliveryStates::STATE_SHIPPED => true,
            OrderDeliveryStates::STATE_RETURNED, OrderDeliveryStates::STATE_PARTIALLY_RETURNED => isset($shippedAt[$delivery->getId()]),
            default => false,
        };
    }

    /**
     * The delivery's positions as line item references, for the line items the order reports.
     *
     * @param array<string, true> $reported
     *
     * @return list<OrderLineQuantity>
     */
    private function positions(OrderDeliveryEntity $delivery, array $reported): array
    {
        $positions = [];
        foreach ($delivery->getPositions() ?? [] as $position) {
            if (isset($reported[$position->getOrderLineItemId()]) && $position->getQuantity() > 0) {
                $positions[] = new OrderLineQuantity($position->getOrderLineItemId(), $position->getQuantity());
            }
        }

        return $positions;
    }

    /**
     * A delivery is the buyer-facing group of what goes where with which method ("Expectations"):
     * Shopware ships every delivery, so its method type is `shipping` and its destination the
     * delivery's address. A delivery that has not shipped yet describes Shopware's shipping
     * window. A cancelled delivery promises nothing and is left out.
     *
     * @param list<OrderDeliveryEntity> $deliveries
     * @param array<string, true>       $reported
     *
     * @return list<OrderExpectation>
     */
    private function expectations(array $deliveries, array $reported): array
    {
        $expectations = [];
        foreach ($deliveries as $delivery) {
            $state = $delivery->getStateMachineState()?->getTechnicalName();
            $address = $delivery->getShippingOrderAddress();
            $positions = $this->positions($delivery, $reported);

            if (OrderDeliveryStates::STATE_CANCELLED === $state || null === $address || [] === $positions) {
                continue;
            }

            $expectations[] = new OrderExpectation(
                $delivery->getId(),
                $positions,
                'shipping',
                $this->postalAddress($address),
                description: \in_array($state, [OrderDeliveryStates::STATE_OPEN, OrderDeliveryStates::STATE_PARTIALLY_SHIPPED], true)
                    ? $this->shippingWindow($delivery)
                    : null,
            );
        }

        return $expectations;
    }

    /**
     * A shipped delivery is a `shipped` event when the shop can say when it shipped and how to
     * track it: "tracking_number" and "tracking_url" are "required if type != processing"
     * (`types/fulfillment_event.json`). The tracking URL is the shipping method's, with `%s`
     * replaced by the code as the Storefront's order page does. A delivery with several tracking
     * codes is left out, because Shopware does not record which positions each parcel holds.
     *
     * @param list<OrderDeliveryEntity>         $deliveries
     * @param array<string, true>               $reported
     * @param array<string, \DateTimeInterface> $shippedAt
     *
     * @return list<OrderFulfillmentEvent>
     */
    private function events(array $deliveries, array $reported, array $shippedAt): array
    {
        $events = [];
        foreach ($deliveries as $delivery) {
            $occurredAt = $shippedAt[$delivery->getId()] ?? null;
            $trackingCodes = array_values(array_filter(
                array_map(trim(...), $delivery->getTrackingCodes()),
                static fn (string $code): bool => '' !== $code,
            ));
            $positions = $this->positions($delivery, $reported);

            if (null === $occurredAt || !$this->isShipped($delivery, $shippedAt) || 1 !== \count($trackingCodes) || [] === $positions) {
                continue;
            }

            $trackingUrl = $this->trackingUrl($delivery, $trackingCodes[0]);
            if (null === $trackingUrl) {
                continue;
            }

            $events[] = new OrderFulfillmentEvent(
                $delivery->getId().'-shipped',
                $occurredAt->format(\DATE_ATOM),
                'shipped',
                $positions,
                trackingNumber: $trackingCodes[0],
                trackingUrl: $trackingUrl,
            );
        }

        return $events;
    }

    private function trackingUrl(OrderDeliveryEntity $delivery, string $trackingCode): ?string
    {
        $method = $delivery->getShippingMethod();
        $template = $method?->getTranslation('trackingUrl') ?? $method?->getTrackingUrl();
        if (!\is_string($template) || '' === trim($template)) {
            return null;
        }

        $url = str_replace('%s', rawurlencode($trackingCode), trim($template));

        return false !== filter_var($url, \FILTER_VALIDATE_URL) ? $url : null;
    }

    private function shippingWindow(OrderDeliveryEntity $delivery): string
    {
        $earliest = $delivery->getShippingDateEarliest()->format('Y-m-d');
        $latest = $delivery->getShippingDateLatest()->format('Y-m-d');

        return $earliest === $latest ? \sprintf('Ships on %s.', $earliest) : \sprintf('Ships between %s and %s.', $earliest, $latest);
    }

    /**
     * The delivery address as a postal address (`common/types/postal_address.json`). An empty
     * Shopware field is left out rather than sent as an empty string.
     */
    private function postalAddress(OrderAddressEntity $address): Address
    {
        $extended = implode(', ', array_filter(
            [$address->getAdditionalAddressLine1(), $address->getAdditionalAddressLine2()],
            static fn (?string $line): bool => null !== $line && '' !== trim($line),
        ));

        $region = $address->getCountryState()?->getTranslation('name') ?? $address->getCountryState()?->getName();

        return new Address(
            streetAddress: $this->nonEmpty($address->getStreet()),
            extendedAddress: $this->nonEmpty($extended),
            addressLocality: $this->nonEmpty($address->getCity()),
            addressRegion: \is_string($region) ? $this->nonEmpty($region) : null,
            addressCountry: $this->nonEmpty($address->getCountry()?->getIso()),
            postalCode: $this->nonEmpty($address->getZipcode()),
            firstName: $this->nonEmpty($address->getFirstName()),
            lastName: $this->nonEmpty($address->getLastName()),
            phoneNumber: $this->nonEmpty($address->getPhoneNumber()),
        );
    }

    private function nonEmpty(?string $value): ?string
    {
        return null !== $value && '' !== trim($value) ? $value : null;
    }

    private function isDiscountLine(OrderLineItemEntity $lineItem): bool
    {
        $unitPrice = $lineItem->getPrice()?->getUnitPrice();

        return null !== $unitPrice && $unitPrice < 0.0;
    }
}
