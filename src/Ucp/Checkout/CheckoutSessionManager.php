<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Ucp\Sdk\Model\Common\Buyer;

/** @internal */
#[Package('checkout')]
final class CheckoutSessionManager implements CheckoutSessionManagerInterface
{
    public function __construct(
        private readonly CheckoutSessionStore $sessionStore,
    ) {
    }

    /**
     * @param list<string>                                                                                        $discountCodes
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $guestAddress
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $guestShippingAddress
     */
    public function save(
        SalesChannelContext $salesChannelContext,
        string $status,
        ?Buyer $buyer,
        array $discountCodes = [],
        ?string $orderId = null,
        ?string $orderDeepLinkCode = null,
        ?array $guestAddress = null,
        ?array $guestShippingAddress = null,
    ): void {
        // The context token is the checkout id until a save after token rotation.
        $metadata = $this->metadata($salesChannelContext->getToken(), $salesChannelContext, $status, $buyer, $discountCodes, $orderId, $orderDeepLinkCode, $guestAddress, $guestShippingAddress);

        $this->sessionStore->save($salesChannelContext, $metadata);
    }

    /**
     * @param list<string>                                                                                        $discountCodes
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $guestAddress
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $guestShippingAddress
     */
    public function saveForCheckoutId(
        string $checkoutId,
        SalesChannelContext $salesChannelContext,
        string $status,
        ?Buyer $buyer,
        array $discountCodes = [],
        ?string $orderId = null,
        ?string $orderDeepLinkCode = null,
        ?array $guestAddress = null,
        ?array $guestShippingAddress = null,
        ?CompletionPaymentResult $payment = null,
    ): void {
        $metadata = $this->metadata($checkoutId, $salesChannelContext, $status, $buyer, $discountCodes, $orderId, $orderDeepLinkCode, $guestAddress, $guestShippingAddress);
        $metadata = [...$metadata, ...($payment?->sessionData() ?? [])];

        $this->sessionStore->save($salesChannelContext, $metadata);

        if ($checkoutId !== $salesChannelContext->getToken()) {
            $this->sessionStore->saveForToken($checkoutId, $salesChannelContext->getSalesChannelId(), $metadata);
        }
    }

    /**
     * @param list<string>                                                                                        $discountCodes
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $guestAddress
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $guestShippingAddress
     *
     * @return array<string, mixed>
     */
    private function metadata(
        string $checkoutId,
        SalesChannelContext $salesChannelContext,
        string $status,
        ?Buyer $buyer,
        array $discountCodes,
        ?string $orderId,
        ?string $orderDeepLinkCode,
        ?array $guestAddress,
        ?array $guestShippingAddress = null,
    ): array {
        $metadata = [
            'status' => $status,
            'buyer' => $this->buyerPayload($buyer),
            'shopwareContextToken' => $salesChannelContext->getToken(),
            'ucpCheckoutId' => $checkoutId,
        ];

        if ([] !== $discountCodes) {
            $metadata['discounts'] = array_map(
                static fn (string $discountCode): array => ['code' => $discountCode],
                $discountCodes,
            );
        }

        if (null !== $orderId) {
            $metadata['orderId'] = $orderId;
        }

        if (null !== $orderDeepLinkCode) {
            $metadata['orderDeepLinkCode'] = $orderDeepLinkCode;
        }

        if (null !== $guestAddress) {
            $metadata['guestAddress'] = $guestAddress;
        }

        if (null !== $guestShippingAddress) {
            $metadata['guestShippingAddress'] = $guestShippingAddress;
        }

        return $metadata;
    }

    /**
     * @return array<string, mixed>
     */
    public function load(string $checkoutId, string $salesChannelId): array
    {
        return $this->sessionStore->load($checkoutId, $salesChannelId);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function buyer(array $metadata): ?Buyer
    {
        return $this->sessionStore->buyer($metadata);
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null
     */
    public function guestAddress(array $metadata): ?array
    {
        return $this->sessionStore->guestAddress($metadata);
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null
     */
    public function guestShippingAddress(array $metadata): ?array
    {
        return $this->sessionStore->guestShippingAddress($metadata);
    }

    /**
     * @return array{email: ?string, firstName: ?string, lastName: ?string, phoneNumber: ?string}|null
     */
    private function buyerPayload(?Buyer $buyer): ?array
    {
        if (null === $buyer) {
            return null;
        }

        return [
            'email' => $buyer->email,
            'firstName' => $buyer->firstName,
            'lastName' => $buyer->lastName,
            'phoneNumber' => $buyer->phoneNumber,
        ];
    }
}
