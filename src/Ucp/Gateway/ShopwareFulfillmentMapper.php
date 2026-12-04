<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Cart\Cart as ShopwareCart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem as ShopwareLineItem;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Writes the checkout's `fulfillment` member (`shopping/extensions/fulfillment.md`, pinned
 * `schemas/shopping/types/fulfillment.json`) from the Shopware cart.
 *
 * A Shopware cart ships everything it delivers with the one shipping method of its context, to the
 * one address of the checkout. That is one `shipping` method covering the delivered line items,
 * with the address as its only destination and one group whose options are the shipping methods
 * the cart can use. Line items Shopware does not deliver (downloads) are in no method, as
 * "Schema" says: "Items not requiring fulfillment (e.g., digital goods) do not need to be
 * assigned to a method".
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareFulfillmentMapper
{
    public const METHOD_ID = 'shipping';

    public const GROUP_ID = 'shipping';

    private const METHOD_TYPE = 'shipping';

    private const DESTINATION_TYPE = 'shipping_address';

    /**
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $address
     * @param list<ShippingOption>                                                                                $options
     *
     * @return array<string, mixed>
     */
    public function toFulfillment(ShopwareCart $cart, SalesChannelContext $context, ?array $address, ?string $destinationId, array $options): array
    {
        $lineItemIds = $this->deliveredLineItemIds($cart);
        if ([] === $lineItemIds) {
            return ['methods' => []];
        }

        $method = [
            'id' => self::METHOD_ID,
            'type' => self::METHOD_TYPE,
            'line_item_ids' => $lineItemIds,
        ];

        if (null !== $address) {
            $id = $destinationId ?? self::destinationId($address);
            $method['selected_destination_id'] = $id;
            $method['destinations'] = [$this->destination($id, $address)];
        }

        $group = [
            'id' => self::GROUP_ID,
            'line_item_ids' => $lineItemIds,
        ];

        $selectedMethodId = $context->getShippingMethod()->getId();
        foreach ($options as $option) {
            if ($option->id === $selectedMethodId) {
                $group['selected_option_id'] = $selectedMethodId;
            }
        }

        $group['options'] = array_map($this->option(...), $options);
        $method['groups'] = [$group];

        return ['methods' => [$method]];
    }

    /**
     * The id of a destination the platform sent without one. It is derived from the address, so
     * reading the checkout again reports the same id for the same address.
     *
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string} $address
     */
    public static function destinationId(array $address): string
    {
        $key = implode("\n", [$address['street'], $address['zipcode'], $address['city'], $address['countryCode'] ?? $address['countryId'] ?? '']);

        return 'dest_'.substr(hash('sha256', $key), 0, 16);
    }

    /**
     * The ids of the top-level line items the cart's deliveries carry, in cart order. A delivery
     * position names the item that is shipped, which for a container is one of its children.
     *
     * @return list<string>
     */
    private function deliveredLineItemIds(ShopwareCart $cart): array
    {
        $delivered = [];
        foreach ($cart->getDeliveries() as $delivery) {
            foreach ($delivery->getPositions() as $position) {
                $delivered[$position->getIdentifier()] = true;
            }
        }

        $ids = [];
        foreach ($cart->getLineItems() as $lineItem) {
            $shipped = array_filter(
                [$lineItem, ...$lineItem->getChildren()->getFlat()],
                static fn (ShopwareLineItem $item): bool => isset($delivered[$item->getId()]),
            );

            if ([] !== $shipped) {
                $ids[] = $lineItem->getId();
            }
        }

        return $ids;
    }

    /**
     * A Shipping Destination is the postal address with its `id` and `type` ("Destinations").
     *
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string} $address
     *
     * @return array<string, string>
     */
    private function destination(string $id, array $address): array
    {
        $destination = [
            'type' => self::DESTINATION_TYPE,
            'id' => $id,
            'street_address' => $address['street'],
            'address_locality' => $address['city'],
            'postal_code' => $address['zipcode'],
        ];

        if (isset($address['countryCode'])) {
            $destination['address_country'] = $address['countryCode'];
        }

        return $destination;
    }

    /**
     * `title` and `totals` are required; `description` is left out, because 2026-04-08 types it
     * as a string and 2026-08-25 as a description object, and the delivery window it would carry
     * is reported in `earliest_fulfillment_time` and `latest_fulfillment_time` in both.
     *
     * @return array<string, mixed>
     */
    private function option(ShippingOption $option): array
    {
        $wire = [
            'id' => $option->id,
            'title' => $option->title,
            'totals' => [['type' => 'total', 'amount' => $option->amount]],
        ];

        if (null !== $option->earliest) {
            $wire['earliest_fulfillment_time'] = $option->earliest->format(\DATE_ATOM);
        }

        if (null !== $option->latest) {
            $wire['latest_fulfillment_time'] = $option->latest->format(\DATE_ATOM);
        }

        return $wire;
    }
}
