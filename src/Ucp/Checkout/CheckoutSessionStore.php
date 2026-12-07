<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Ucp\Sdk\Domain\Common\Buyer;

/** @internal */
#[Package('checkout')]
final class CheckoutSessionStore
{
    private const PAYLOAD_KEY = 'swagAgenticCommerce';
    private const CHECKOUT_KEY = 'ucpCheckout';
    private const CONTEXT_TOKEN_KEY = 'shopwareContextToken';
    private const CHECKOUT_ID_KEY = 'ucpCheckoutId';
    private const STATUS_KEY = 'status';
    private const STATUS_OPEN = 'open';
    private const STATUS_CANCELED = 'canceled';
    private const SHIPPING_DESTINATION_ID_KEY = 'shippingDestinationId';
    private const ORDER_ID_KEY = 'orderId';
    private const ORDER_DEEP_LINK_CODE_KEY = 'orderDeepLinkCode';
    private const PLATFORM_KEY = 'platform';

    public function __construct(
        private readonly SalesChannelContextPersister $persister,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function load(string $token, string $salesChannelId, ?string $customerId = null): array
    {
        $payload = $this->persister->load($token, $salesChannelId, $customerId);

        return \is_array($payload[self::PAYLOAD_KEY][self::CHECKOUT_KEY] ?? null)
            ? $payload[self::PAYLOAD_KEY][self::CHECKOUT_KEY]
            : [];
    }

    /**
     * Writes the session of an open or canceled checkout. The buyer is replaced as a whole, so a
     * request that sends none clears the stored one; an address is kept until a new one replaces it.
     *
     * With a `$checkoutId` that is not the context's token, which happens once guest registration
     * rotated the token, the session is also written under the checkout id, so the id the agent holds
     * still finds it and the token it now lives under.
     *
     * A `$platform` is written once, by the request that creates the checkout, and kept by every later
     * save: the persister merges into the stored payload, and moves it to the new token when guest
     * registration rotates it. An order the buyer places on this session records it
     * ({@see platform()}).
     *
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $billingAddress
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $shippingAddress
     */
    public function saveSession(SalesChannelContext $context, bool $canceled, ?Buyer $buyer, ?array $billingAddress, ?array $shippingAddress, ?string $checkoutId = null, ?OrderPlatform $platform = null): void
    {
        $metadata = $this->metadata($checkoutId ?? $context->getToken(), $context, $canceled ? self::STATUS_CANCELED : self::STATUS_OPEN, $buyer, $billingAddress, $shippingAddress);

        if (null !== $platform) {
            $metadata[self::PLATFORM_KEY] = [
                'scope' => $platform->scope,
                'webhookUrl' => $platform->webhookUrl,
                'businessBaseUri' => $platform->businessBaseUri,
            ];
        }

        $this->saveUnderCheckoutId($context, $checkoutId, $metadata);
    }

    /**
     * Writes the session of a checkout whose order is placed: the order, how its payment stands, and
     * what a guest needs to read the order back.
     *
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $billingAddress
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $shippingAddress
     */
    public function savePlacedOrder(
        string $checkoutId,
        SalesChannelContext $context,
        ?Buyer $buyer,
        ?array $billingAddress,
        ?array $shippingAddress,
        OrderEntity $order,
        CompletionPaymentResult $payment,
    ): void {
        $metadata = [
            ...$this->metadata($checkoutId, $context, $payment->status->value, $buyer, $billingAddress, $shippingAddress),
            self::ORDER_ID_KEY => $order->getId(),
            self::ORDER_DEEP_LINK_CODE_KEY => $order->getDeepLinkCode(),
            ...$payment->sessionData(),
        ];

        $this->saveUnderCheckoutId($context, $checkoutId, $metadata);
    }

    /**
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $billingAddress
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $shippingAddress
     *
     * @return array<string, mixed>
     */
    private function metadata(string $checkoutId, SalesChannelContext $context, string $status, ?Buyer $buyer, ?array $billingAddress, ?array $shippingAddress): array
    {
        $metadata = [
            self::STATUS_KEY => $status,
            self::CONTEXT_TOKEN_KEY => $context->getToken(),
            // The token moves on with guest registration, so an order placed under it later still
            // needs to know which checkout it completes.
            self::CHECKOUT_ID_KEY => $checkoutId,
            'buyer' => null === $buyer ? null : [
                'email' => $buyer->email,
                'firstName' => $buyer->firstName,
                'lastName' => $buyer->lastName,
                'phoneNumber' => $buyer->phoneNumber,
            ],
        ];

        if (null !== $billingAddress) {
            $metadata['guestAddress'] = self::replacing($billingAddress);
        }

        if (null !== $shippingAddress) {
            $metadata['guestShippingAddress'] = self::replacing($shippingAddress);
        }

        return $metadata;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function saveUnderCheckoutId(SalesChannelContext $context, ?string $checkoutId, array $metadata): void
    {
        $this->save($context, $metadata);

        if (null !== $checkoutId && $checkoutId !== $context->getToken()) {
            $this->saveForToken($checkoutId, $context->getSalesChannelId(), $metadata);
        }
    }

    /**
     * The persister merges the new payload into the stored one (`array_replace_recursive`), so an
     * address without a country would keep the country of the address before. Writing every key,
     * null where absent, makes a new address replace the old one as a whole.
     *
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string} $address
     *
     * @return array<string, string|null>
     */
    private static function replacing(array $address): array
    {
        return array_merge(['countryCode' => null, 'countryId' => null], $address);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function isCanceled(array $metadata): bool
    {
        return self::STATUS_CANCELED === ($metadata[self::STATUS_KEY] ?? null);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function save(SalesChannelContext $context, array $metadata): void
    {
        $this->saveForToken($context->getToken(), $context->getSalesChannelId(), $metadata, $context->getCustomer()?->getId());
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function saveForToken(string $token, string $salesChannelId, array $metadata, ?string $customerId = null): void
    {
        $this->persister->save(
            $token,
            [
                self::PAYLOAD_KEY => [
                    self::CHECKOUT_KEY => $metadata,
                ],
            ],
            $salesChannelId,
            $customerId,
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function contextToken(array $metadata, string $fallbackToken): string
    {
        return $this->storedContextToken($metadata) ?? $fallbackToken;
    }

    /**
     * The checkout the session belongs to. A session written without the key, by a plugin version
     * before it, falls back to the context token of its last save, which was the checkout id until
     * guest registration rotated the token.
     *
     * @param array<string, mixed> $metadata
     */
    public function checkoutId(array $metadata): ?string
    {
        $checkoutId = $metadata[self::CHECKOUT_ID_KEY] ?? null;

        return \is_string($checkoutId) && '' !== $checkoutId ? $checkoutId : $this->storedContextToken($metadata);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function storedContextToken(array $metadata): ?string
    {
        $token = $metadata[self::CONTEXT_TOKEN_KEY] ?? null;

        return \is_string($token) && '' !== $token ? $token : null;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function buyer(array $metadata): ?Buyer
    {
        $buyer = $metadata['buyer'] ?? null;
        if (!\is_array($buyer)) {
            return null;
        }

        return new Buyer(
            email: isset($buyer['email']) && \is_string($buyer['email']) ? $buyer['email'] : null,
            firstName: isset($buyer['firstName']) && \is_string($buyer['firstName']) ? $buyer['firstName'] : null,
            lastName: isset($buyer['lastName']) && \is_string($buyer['lastName']) ? $buyer['lastName'] : null,
            phoneNumber: isset($buyer['phoneNumber']) && \is_string($buyer['phoneNumber']) ? $buyer['phoneNumber'] : null,
        );
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null
     */
    public function guestAddress(array $metadata): ?array
    {
        return $this->storedAddress($metadata['guestAddress'] ?? null);
    }

    /**
     * The shipping address, when the agent stated one distinct from the billing address.
     *
     * Absent for every session written before the two were separated, and for every
     * agent that supplies only one — the caller falls back to the billing address, which
     * is what Shopware did implicitly before.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null
     */
    public function guestShippingAddress(array $metadata): ?array
    {
        return $this->storedAddress($metadata['guestShippingAddress'] ?? null);
    }

    /**
     * The platform that created the checkout, as the creating request named it. Null for a session
     * written before the platform was recorded, and for a checkout created without a platform profile.
     *
     * @param array<string, mixed> $metadata
     */
    public function platform(array $metadata): ?OrderPlatform
    {
        $platform = $metadata[self::PLATFORM_KEY] ?? null;
        if (!\is_array($platform)) {
            return null;
        }

        $scope = $platform['scope'] ?? null;
        $businessBaseUri = $platform['businessBaseUri'] ?? null;
        $webhookUrl = $platform['webhookUrl'] ?? null;
        if (!\is_string($scope) || '' === $scope || !\is_string($businessBaseUri) || '' === $businessBaseUri) {
            return null;
        }

        return new OrderPlatform($scope, \is_string($webhookUrl) && '' !== $webhookUrl ? $webhookUrl : null, $businessBaseUri);
    }

    /**
     * The `id` the platform gave the shipping destination it sent, null when it gave none.
     *
     * @param array<string, mixed> $metadata
     */
    public function shippingDestinationId(array $metadata): ?string
    {
        $id = $metadata[self::SHIPPING_DESTINATION_ID_KEY] ?? null;

        return \is_string($id) && '' !== $id ? $id : null;
    }

    /**
     * Stored next to the address it names, and replaced with it: a new address without an `id`
     * clears the one before.
     */
    public function saveShippingDestinationId(SalesChannelContext $context, ?string $id, ?string $checkoutId = null): void
    {
        $this->saveUnderCheckoutId($context, $checkoutId, [self::SHIPPING_DESTINATION_ID_KEY => $id]);
    }

    /**
     * @return array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null
     */
    private function storedAddress(mixed $guestAddress): ?array
    {
        if (!\is_array($guestAddress)) {
            return null;
        }

        $street = $guestAddress['street'] ?? null;
        $zipcode = $guestAddress['zipcode'] ?? null;
        $city = $guestAddress['city'] ?? null;
        if (!\is_string($street) || !\is_string($zipcode) || !\is_string($city)) {
            return null;
        }

        $payload = [
            'street' => $street,
            'zipcode' => $zipcode,
            'city' => $city,
        ];

        if (isset($guestAddress['countryCode']) && \is_string($guestAddress['countryCode']) && '' !== $guestAddress['countryCode']) {
            $payload['countryCode'] = $guestAddress['countryCode'];
        }

        if (isset($guestAddress['countryId']) && \is_string($guestAddress['countryId']) && '' !== $guestAddress['countryId']) {
            $payload['countryId'] = $guestAddress['countryId'];
        }

        return $payload;
    }
}
