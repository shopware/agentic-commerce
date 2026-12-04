<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Error\MessageSeverity;

/**
 * What a create or update request selects in its `fulfillment` member, checked against what the
 * checkout offers.
 *
 * The checkout offers one `shipping` method (see `ShopwareFulfillmentMapper`). A selection the
 * business does not recognize is rejected, never replaced: `shopping/extensions/fulfillment.md`
 * ("Selection and Location Identity") requires that for `selected_destination_id` ("MUST NOT
 * silently substitute another destination ... rejects it rather than replacing it"), and this class
 * treats the other two ways a platform selects the same way: a destination it references by `id`
 * alone, and a group's `selected_option_id`. A rejection is a recoverable error whose `path`
 * selects the attempted field.
 *
 * The address itself is read by `CheckoutGuestAddressPayloadResolver`; this class only takes the
 * `id` the platform gave the destination it sent, so the response can echo it.
 *
 * @internal
 */
#[Package('checkout')]
final class FulfillmentSelection
{
    public const REJECTION_CODE = 'invalid_selection';

    private const ADDRESS_FIELDS = ['street_address', 'extended_address', 'postal_code', 'address_locality', 'address_region', 'address_country', 'address'];

    /**
     * @param array<array-key, mixed>|null $destination the submitted destination the address is read from
     * @param list<Message>                $rejections
     */
    private function __construct(
        public readonly ?string $shippingMethodId,
        public readonly ?array $destination,
        public readonly ?string $destinationId,
        public readonly bool $rejectsDestination,
        public readonly array $rejections,
        private readonly mixed $legacyShippingAddress = null,
    ) {
    }

    /**
     * Whether the request sends a new address, which then replaces the stored one.
     */
    public function carriesDestination(): bool
    {
        return null !== $this->destination;
    }

    /**
     * The `fulfillment` member reduced to the one destination this selection takes the address
     * from, for `CheckoutGuestAddressPayloadResolver`. The selected id and the stored address then
     * always come from the same destination. Null when the request sends no address, or when its
     * destination was rejected.
     *
     * @return array<string, mixed>|null
     */
    public function addressSource(): ?array
    {
        if ($this->rejectsDestination) {
            return null;
        }

        if (null !== $this->destination) {
            return ['methods' => [['type' => 'shipping', 'destinations' => [$this->destination]]]];
        }

        return null !== $this->legacyShippingAddress ? ['shipping_address' => $this->legacyShippingAddress] : null;
    }

    /**
     * @param array<string, mixed>|null $fulfillment          the request's `fulfillment` member
     * @param string|null               $currentDestinationId the id of the destination the checkout has
     * @param \Closure(): list<string>  $optionIds            the ids of the options the checkout offers, asked
     *                                                        for only when the request selects one, because
     *                                                        pricing the options recalculates the cart
     */
    public static function read(?array $fulfillment, ?string $currentDestinationId, \Closure $optionIds): self
    {
        $legacyShippingAddress = $fulfillment['shipping_address'] ?? null;
        $methods = $fulfillment['methods'] ?? null;
        if (!\is_array($methods)) {
            return new self(null, null, null, false, [], $legacyShippingAddress);
        }

        $shippingMethodId = null;
        $decided = false;
        $destination = null;
        $destinationId = null;
        $rejections = [];
        $optionRejections = [];

        foreach ($methods as $methodIndex => $method) {
            if (!\is_array($method)) {
                continue;
            }

            $path = \sprintf('$.fulfillment.methods[%s]', (string) $methodIndex);
            $offered = self::isShipping($method);
            $entries = self::destinations($method);
            $addressIds = array_values(array_filter(array_map(static fn (array $entry): ?string => $entry['address'] ? $entry['id'] : null, $entries), static fn (?string $id): bool => null !== $id));
            $references = array_filter($entries, static fn (array $entry): bool => !$entry['address'] && null !== $entry['id']);
            $known = $offered ? array_values(array_filter([...$addressIds, $currentDestinationId], static fn (?string $id): bool => null !== $id)) : [];

            foreach ($references as $reference) {
                if (!\in_array($reference['id'], $known, true)) {
                    $rejections[] = self::rejection(\sprintf('%s.destinations[%s].id', $path, (string) $reference['index']), \sprintf('The checkout has no destination "%s" for this method.', (string) $reference['id']));
                }
            }

            $selected = self::string($method['selected_destination_id'] ?? null);
            if (null !== $selected && !\in_array($selected, $known, true)) {
                $rejections[] = self::rejection($path.'.selected_destination_id', \sprintf('The checkout has no destination "%s" for this method.', $selected));
            }

            if ($offered && !$decided) {
                [$decided, $destination] = self::chosen($entries, $selected, $currentDestinationId);
                $destinationId = null !== $destination ? self::string($destination['id'] ?? null) : null;
            }

            $groups = \is_array($method['groups'] ?? null) ? $method['groups'] : [];
            foreach ($groups as $groupIndex => $group) {
                $selectedOption = \is_array($group) ? self::string($group['selected_option_id'] ?? null) : null;
                if (null === $selectedOption) {
                    continue;
                }

                if ($offered && \in_array($selectedOption, $optionIds(), true)) {
                    $shippingMethodId = $selectedOption;

                    continue;
                }

                $optionRejections[] = self::rejection(\sprintf('%s.groups[%s].selected_option_id', $path, (string) $groupIndex), \sprintf('The checkout offers no fulfillment option "%s" here.', $selectedOption));
            }
        }

        return new self($shippingMethodId, $destination, $destinationId, [] !== $rejections, [...$rejections, ...$optionRejections], $legacyShippingAddress);
    }

    /**
     * The checkout's only method is `shipping`. An update may leave `type` out and name the method
     * by its `id` (`types/fulfillment_method.json`, `ucp_request`).
     *
     * @param array<array-key, mixed> $method
     */
    private static function isShipping(array $method): bool
    {
        $type = $method['type'] ?? null;
        if (null !== $type) {
            return 'shipping' === $type;
        }

        $id = $method['id'] ?? null;

        return null === $id || ShopwareFulfillmentMapper::METHOD_ID === $id;
    }

    /**
     * Which destination of an offered method the checkout takes. The selection governs: a
     * `selected_destination_id` names a submitted destination with an address, which replaces the
     * current one, or the current destination, which stays and leaves the other submitted ones
     * unused. Without a selection the first destination is taken, as the address resolver always
     * did; a first destination that only references the current one by `id` keeps it.
     *
     * @param list<array{index: array-key, id: string|null, address: bool, destination: array<array-key, mixed>}> $entries
     *
     * @return array{0: bool, 1: array<array-key, mixed>|null} whether the method decided, and the destination to read the address from
     */
    private static function chosen(array $entries, ?string $selected, ?string $currentDestinationId): array
    {
        if (null !== $selected) {
            foreach ($entries as $entry) {
                if ($entry['address'] && $entry['id'] === $selected) {
                    return [true, $entry['destination']];
                }
            }

            return [$selected === $currentDestinationId, null];
        }

        $first = $entries[0] ?? null;
        if (null === $first) {
            return [false, null];
        }

        return [true, $first['address'] ? $first['destination'] : null];
    }

    /**
     * The destinations of a method, each with its `id` and whether it carries an address or only
     * references a destination by `id`.
     *
     * @param array<array-key, mixed> $method
     *
     * @return list<array{index: array-key, id: string|null, address: bool, destination: array<array-key, mixed>}>
     */
    private static function destinations(array $method): array
    {
        $entries = [];

        foreach (\is_array($method['destinations'] ?? null) ? $method['destinations'] : [] as $index => $destination) {
            if (!\is_array($destination)) {
                continue;
            }

            $entries[] = [
                'index' => $index,
                'id' => self::string($destination['id'] ?? null),
                'address' => [] !== array_intersect(self::ADDRESS_FIELDS, array_keys($destination)),
                'destination' => $destination,
            ];
        }

        return $entries;
    }

    private static function rejection(string $path, string $content): Message
    {
        return new Message(MessageType::Error, $content, self::REJECTION_CODE, $path, 'plain', MessageSeverity::Recoverable);
    }

    private static function string(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
