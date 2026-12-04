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
     * @param list<Message> $rejections
     */
    private function __construct(
        public readonly ?string $shippingMethodId,
        public readonly bool $carriesDestination,
        public readonly ?string $destinationId,
        public readonly bool $rejectsDestination,
        public readonly array $rejections,
    ) {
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
        $methods = $fulfillment['methods'] ?? null;
        if (!\is_array($methods)) {
            return new self(null, false, null, false, []);
        }

        $shippingMethodId = null;
        $carriesDestination = false;
        $destinationId = null;
        $rejections = [];
        $optionRejections = [];

        foreach ($methods as $methodIndex => $method) {
            if (!\is_array($method)) {
                continue;
            }

            $path = \sprintf('$.fulfillment.methods[%s]', (string) $methodIndex);
            $offered = self::isShipping($method);
            [$addressIds, $references] = self::destinations($method);
            $known = $offered ? array_values(array_filter([...$addressIds, $currentDestinationId], static fn (?string $id): bool => null !== $id)) : [];

            foreach ($references as $destinationIndex => $reference) {
                if (!\in_array($reference, $known, true)) {
                    $rejections[] = self::rejection(\sprintf('%s.destinations[%s].id', $path, (string) $destinationIndex), \sprintf('The checkout has no destination "%s" for this method.', $reference));
                }
            }

            $selected = self::string($method['selected_destination_id'] ?? null);
            if (null !== $selected && !\in_array($selected, $known, true)) {
                $rejections[] = self::rejection($path.'.selected_destination_id', \sprintf('The checkout has no destination "%s" for this method.', $selected));
            }

            if ($offered && !$carriesDestination && [] !== $addressIds) {
                $carriesDestination = true;
                $destinationId = \in_array($selected, $addressIds, true) ? $selected : $addressIds[0];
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

        return new self($shippingMethodId, $carriesDestination, $destinationId, [] !== $rejections, [...$rejections, ...$optionRejections]);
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
     * The `id`s of the destinations that carry an address (null where one has none), and the ones
     * that only reference a destination by `id`, keyed by their index.
     *
     * @param array<array-key, mixed> $method
     *
     * @return array{0: list<string|null>, 1: array<array-key, string>}
     */
    private static function destinations(array $method): array
    {
        $addresses = [];
        $references = [];

        foreach (\is_array($method['destinations'] ?? null) ? $method['destinations'] : [] as $index => $destination) {
            if (!\is_array($destination)) {
                continue;
            }

            $id = self::string($destination['id'] ?? null);
            if ([] !== array_intersect(self::ADDRESS_FIELDS, array_keys($destination))) {
                $addresses[] = $id;
            } elseif (null !== $id) {
                $references[$index] = $id;
            }
        }

        return [$addresses, $references];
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
