<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Cart\Cart as ShopwareCart;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Cart\CartSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutContinueUrlBuilderInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutGuestAddressPayloadResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutLegalLinkBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
use Swag\AgenticCommerce\Ucp\SalesChannel\ContextTokenGenerator;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\CheckoutCompleteCommand;
use Ucp\Sdk\Domain\Checkout\CheckoutCreateCommand;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Checkout\CheckoutUpdateCommand;
use Ucp\Sdk\Domain\Common\Buyer;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Error\BusinessOutcomeException;
use Ucp\Sdk\Error\MessageSeverity;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * A checkout is the Shopware cart under one context token, which is also its UCP id, so a checkout
 * created from a cart keeps the cart's id.
 *
 * The cart is read and changed through `ShopwareCartGateway`, so line items and promotions behave
 * as they do for a cart. What the checkout adds, the buyer, the shipping and billing address and
 * whether the checkout was canceled, lives next to the cart in the context's payload.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareCheckoutGateway
{
    public function __construct(
        private readonly ShopwareCartGateway $cartGateway,
        private readonly ShopwareCheckoutMapper $mapper,
        private readonly CheckoutSessionStore $sessionStore,
        private readonly CartSessionStore $cartSessions,
        private readonly CheckoutGuestAddressPayloadResolver $addressResolver,
        private readonly CheckoutContinueUrlBuilderInterface $continueUrlBuilder,
        private readonly CheckoutLegalLinkBuilder $legalLinkBuilder,
        private readonly ContextTokenGenerator $contextTokenGenerator,
    ) {
    }

    /**
     * With a `cart_id` the checkout takes the cart as it is and ignores the request's line items
     * and discount codes, and converting a cart that already has an open checkout answers with that
     * checkout, as `shopping/cart/index.md` ("Cart-to-Checkout Conversion") defines.
     *
     * @throws ResourceNotFoundException when the `cart_id` names no cart this plugin handed out
     * @throws BusinessOutcomeException  when a requested product did not end up in the cart
     */
    public function create(CheckoutCreateCommand $command, RequestContext $requestContext): Checkout
    {
        $cartId = $command->cartId;

        if (null !== $cartId && '' !== $cartId) {
            [$context, $cart] = $this->cartGateway->loadCheckoutCart($cartId, $requestContext);

            if (!$this->cartSessions->isKnown($context)) {
                throw ResourceNotFoundException::forResource('cart', $cartId);
            }

            $existing = $this->sessionStore->load($context->getToken(), $context->getSalesChannelId(), $context->getCustomer()?->getId());
            if ([] !== $existing && !$this->sessionStore->isCanceled($existing)) {
                return $this->open($cart, $context, $cartId, $this->sessionStore->buyer($existing), $this->storedAddress($existing));
            }

            $submittedCodes = null;
        } else {
            $submittedCodes = $this->discountCodes($command->extensions);
            [$context, $cart] = $this->cartGateway->synchronizeCheckoutCart($this->contextTokenGenerator->generate(), $command->lineItems, $submittedCodes ?? [], $requestContext);
        }

        $addresses = $this->addressResolver->resolveAddresses($this->fulfillment($command->extensions), null, $command->payment);
        $this->sessionStore->saveSession($context, false, $command->buyer, $addresses['billing'], $addresses['shipping']);

        return $this->open($cart, $context, $context->getToken(), $command->buyer, $addresses['billing'] ?? $addresses['shipping'], $submittedCodes);
    }

    /**
     * @throws ResourceNotFoundException when no checkout was created under this id
     */
    public function get(string $id, RequestContext $requestContext): Checkout
    {
        [$context, $cart, $metadata] = $this->load($id, $requestContext);

        if ($this->sessionStore->isCanceled($metadata)) {
            return $this->canceled($cart, $context, $id, $this->sessionStore->buyer($metadata));
        }

        $buyer = $this->sessionStore->buyer($metadata);

        return $this->open($cart, $context, $id, $buyer, $this->storedAddress($metadata));
    }

    /**
     * The request replaces line items, discount codes and buyer, as the specification's "Update
     * Checkout" defines. The address is kept until a new one replaces it, because the response does
     * not carry it back to the platform.
     *
     * @throws ResourceNotFoundException when no checkout was created under this id
     * @throws BusinessOutcomeException  when the checkout was canceled, or a requested product did not end up in the cart
     */
    public function update(CheckoutUpdateCommand $command, RequestContext $requestContext): Checkout
    {
        [, , $metadata] = $this->load($command->id, $requestContext);

        if ($this->sessionStore->isCanceled($metadata)) {
            throw new BusinessOutcomeException('checkout_canceled', 'Canceled checkout sessions cannot be updated.');
        }

        $submittedCodes = $this->discountCodes($command->extensions);
        [$context, $cart] = $this->cartGateway->synchronizeCheckoutCart($command->id, $command->lineItems, $submittedCodes ?? [], $requestContext);

        $addresses = $this->addressResolver->resolveAddresses($this->fulfillment($command->extensions), $metadata, $command->payment);
        $this->sessionStore->saveSession($context, false, $command->buyer, $addresses['billing'], $addresses['shipping']);

        return $this->open($cart, $context, $command->id, $command->buyer, $addresses['billing'] ?? $addresses['shipping'], $submittedCodes);
    }

    /**
     * Completion needs a payment instrument of an advertised handler, and the payment code is not
     * ported yet. Until it is, a complete request is answered with the checkout as it stands and
     * the error that says why it cannot be placed.
     *
     * @throws ResourceNotFoundException when no checkout was created under this id
     * @throws BusinessOutcomeException  when the checkout was canceled
     */
    public function complete(CheckoutCompleteCommand $command, RequestContext $requestContext): Checkout
    {
        [$context, $cart, $metadata] = $this->load($command->id, $requestContext);

        if ($this->sessionStore->isCanceled($metadata)) {
            throw new BusinessOutcomeException('checkout_canceled', 'Canceled checkout sessions cannot be completed.');
        }

        $buyer = $this->sessionStore->buyer($metadata);
        $address = $this->storedAddress($metadata);
        $refusal = new Message(
            MessageType::Error,
            'This shop cannot take payment through UCP yet, so the checkout cannot be completed.',
            'payment_required',
            '$.payment',
            'plain',
            MessageSeverity::Recoverable,
        );

        return $this->open($cart, $context, $command->id, $buyer, $address, null, [$refusal], CheckoutStatus::Incomplete);
    }

    /**
     * @throws ResourceNotFoundException when no checkout was created under this id
     * @throws BusinessOutcomeException  when the checkout was canceled already
     */
    public function cancel(string $id, RequestContext $requestContext): Checkout
    {
        [$context, , $metadata] = $this->load($id, $requestContext);

        if ($this->sessionStore->isCanceled($metadata)) {
            throw new BusinessOutcomeException('checkout_canceled', 'The checkout session is canceled already.');
        }

        $buyer = $this->sessionStore->buyer($metadata);
        $this->cartGateway->cancelCart($id, $requestContext);
        $this->sessionStore->saveSession($context, true, $buyer, null, null);
        [, $emptyCart] = $this->cartGateway->loadCheckoutCart($id, $requestContext);

        return $this->canceled($emptyCart, $context, $id, $buyer);
    }

    /**
     * @return array{0: SalesChannelContext, 1: ShopwareCart, 2: array<string, mixed>}
     *
     * @throws ResourceNotFoundException when no checkout was created under this id
     */
    private function load(string $id, RequestContext $requestContext): array
    {
        [$context, $cart] = $this->cartGateway->loadCheckoutCart($id, $requestContext);
        $metadata = $this->sessionStore->load($context->getToken(), $context->getSalesChannelId(), $context->getCustomer()?->getId());

        if ([] === $metadata) {
            throw ResourceNotFoundException::forResource('checkout', $id);
        }

        return [$context, $cart, $metadata];
    }

    /**
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $address
     * @param list<string>|null                                                                                   $submittedCodes
     * @param list<Message>                                                                                       $messages
     */
    private function open(
        ShopwareCart $cart,
        SalesChannelContext $context,
        string $id,
        ?Buyer $buyer,
        ?array $address,
        ?array $submittedCodes = null,
        array $messages = [],
        ?CheckoutStatus $forcedStatus = null,
    ): Checkout {
        [$status, $missing] = $this->mapper->readiness($cart, $buyer, null !== $address);

        return $this->mapper->toCheckout(
            $cart,
            $context,
            $id,
            $forcedStatus ?? $status,
            $buyer,
            $this->continueUrlBuilder->build($id, $context->getSalesChannelId()),
            $this->legalLinkBuilder->build($context),
            [...$missing, ...$messages],
            $submittedCodes,
        );
    }

    private function canceled(ShopwareCart $cart, SalesChannelContext $context, string $id, ?Buyer $buyer): Checkout
    {
        return $this->mapper->toCheckout(
            $cart,
            $context,
            $id,
            CheckoutStatus::Canceled,
            $buyer,
            null,
            $this->legalLinkBuilder->build($context),
        );
    }

    /**
     * @param array<string, mixed> $extensions
     *
     * @return list<string>|null null when the request carried no `discounts.codes`; the cart is then
     *                           synchronized with none, as the request replaces the codes
     */
    private function discountCodes(array $extensions): ?array
    {
        $discounts = $extensions['discounts'] ?? null;
        $codes = \is_array($discounts) ? ($discounts['codes'] ?? null) : null;

        return \is_array($codes) ? array_values(array_filter($codes, static fn (mixed $code): bool => \is_string($code))) : null;
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null
     */
    private function storedAddress(array $metadata): ?array
    {
        return $this->sessionStore->guestShippingAddress($metadata) ?? $this->sessionStore->guestAddress($metadata);
    }

    /**
     * @param array<string, mixed> $extensions
     *
     * @return array<string, mixed>|null
     */
    private function fulfillment(array $extensions): ?array
    {
        $fulfillment = $extensions['fulfillment'] ?? null;

        return \is_array($fulfillment) ? $fulfillment : null;
    }
}
