<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Cart\Cart as ShopwareCart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem as ShopwareLineItem;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Cart\CartSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompleter;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutContinueUrlBuilderInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutGuestAddressPayloadResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutLegalLinkBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CheckoutPaymentSelector;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\PaymentFailedMessage;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedSessionOffer;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Swag\AgenticCommerce\Ucp\SalesChannel\ContextTokenGenerator;
use Swag\AgenticCommerce\Ucp\SalesChannel\LocalePreference;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\CheckoutCompleteCommand;
use Ucp\Sdk\Domain\Checkout\CheckoutCreateCommand;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Checkout\CheckoutUpdateCommand;
use Ucp\Sdk\Domain\Checkout\Payment;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Domain\Common\Buyer;
use Ucp\Sdk\Domain\Common\LineItem as UcpLineItem;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Error\BusinessOutcomeException;
use Ucp\Sdk\Error\MessageSeverity;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * A checkout is the Shopware cart under one context token, which is also its UCP id, so a checkout
 * created from a cart keeps the cart's id.
 *
 * The cart is read and changed through `ShopwareCartGateway`, so line items and promotions behave
 * as they do for a cart. What the checkout adds, the buyer, the shipping and billing address and
 * whether the checkout was canceled, lives next to the cart in the context's payload.
 *
 * Completing the checkout registers the buyer as a guest, which rotates the context token, and
 * places the order. From then on the checkout id is the key to a session that names the token the
 * order was placed under, and the checkout is read from its order.
 *
 * Fulfillment (`shopping/extensions/fulfillment.md`) is the context's shipping method: the options
 * are the shipping methods the cart can use, selecting one switches the context to it, and the
 * destination is the stored shipping address.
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
        private readonly SalesChannelContextResolver $contextResolver,
        private readonly CheckoutCompletionStoreInterface $completionStore,
        private readonly OrderGatewayInterface $orderGateway,
        private readonly OrderPermalinkBuilder $permalinkBuilder,
        private readonly CheckoutPaymentSelector $paymentSelector,
        private readonly CheckoutCompleter $completer,
        private readonly ShopwareShippingOptions $shippingOptions,
        private readonly ShopwareFulfillmentMapper $fulfillmentMapper,
        private readonly EmbeddedSessionOffer $embeddedOffer,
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
                if (null !== $this->completionStore->completedOrderId($cartId)) {
                    return $this->get($cartId, $requestContext);
                }

                // A completion that was refused after the guest registered moved the cart to a rotated token.
                $token = $this->sessionStore->contextToken($existing, $cartId);
                if ($token !== $context->getToken()) {
                    [$context, $cart] = $this->cartGateway->loadCheckoutCart($token, $requestContext);
                }

                return $this->open($requestContext, $cart, $context, $cartId, $this->sessionStore->buyer($existing), $this->storedAddress($existing), destinationId: $this->sessionStore->shippingDestinationId($existing));
            }

            $submittedCodes = null;
        } else {
            $submittedCodes = $command->discountCodes;
            [$context, $cart] = $this->cartGateway->synchronizeCheckoutCart($this->contextTokenGenerator->generate(), $command->lineItems, $submittedCodes ?? [], $requestContext, LocalePreference::fromCheckoutContext($command->context));
        }

        $selection = FulfillmentSelection::read($this->fulfillment($command->extensions), null, fn (): array => $this->optionIds($cart, $context));
        // Read before anything is switched, so a malformed address persists nothing. A refused
        // destination is not replaced by another one of the request.
        $addresses = $this->addressResolver->resolveAddresses($selection->addressSource(), null, $command->payment);

        [$context, $cart, $paymentMessages] = $this->selectPayment($command->payment, $context, $cart, $requestContext);
        [$context, $cart] = $this->selectShippingMethod($selection, $context, $cart, $requestContext);

        // The creating platform is the one an order the buyer places on this session belongs to
        // (decisions log, O15).
        $this->sessionStore->saveSession($context, false, $command->buyer, $addresses['billing'], $addresses['shipping'], platform: OrderPlatform::fromRequestContext($requestContext));
        $destinationId = $selection->carriesDestination() && !$selection->rejectsDestination ? $selection->destinationId : null;
        $this->sessionStore->saveShippingDestinationId($context, $destinationId);

        return $this->open($requestContext, $cart, $context, $context->getToken(), $command->buyer, $addresses['shipping'], $submittedCodes, [...$paymentMessages, ...$selection->rejections], [] !== $selection->rejections ? CheckoutStatus::Incomplete : null, $destinationId);
    }

    /**
     * @throws ResourceNotFoundException when no checkout was created under this id
     */
    public function get(string $id, RequestContext $requestContext): Checkout
    {
        [$placedOrderId, $metadata] = $this->loadSession($id, $requestContext);

        if (null !== $placedOrderId) {
            return $this->placed($placedOrderId, $id, $metadata, $requestContext);
        }

        [$context, $cart] = $this->cartGateway->loadCheckoutCart($this->sessionStore->contextToken($metadata, $id), $requestContext);

        if ($this->sessionStore->isCanceled($metadata)) {
            return $this->canceled($cart, $context, $id, $this->sessionStore->buyer($metadata));
        }

        return $this->open($requestContext, $cart, $context, $id, $this->sessionStore->buyer($metadata), $this->storedAddress($metadata), destinationId: $this->sessionStore->shippingDestinationId($metadata));
    }

    /**
     * The request replaces line items, discount codes and buyer, as the specification's "Update
     * Checkout" defines. The address is kept until a new one replaces it (decision K9).
     *
     * A fulfillment selection the checkout does not recognize rejects the whole update: the
     * checkout is returned unchanged with a recoverable error, as `shopping/extensions/fulfillment.md`
     * ("Selection and Location Identity") requires for a rejected Update.
     *
     * Once the order is placed the checkout is `completed` and immutable (`shopping/checkout/index.md`,
     * "Guidelines": "After a checkout session reaches the state completed, it is considered
     * immutable"). Only while its payment failed may an update choose another payment instrument.
     *
     * @throws ResourceNotFoundException when no checkout was created under this id
     * @throws BusinessOutcomeException  when the checkout was canceled or completed, or a requested product did not end up in the cart
     */
    public function update(CheckoutUpdateCommand $command, RequestContext $requestContext): Checkout
    {
        [$placedOrderId, $metadata] = $this->loadSession($command->id, $requestContext);

        if (null !== $placedOrderId) {
            return $this->updatePlacedOrder($placedOrderId, $command, $metadata, $requestContext);
        }

        if ($this->sessionStore->isCanceled($metadata)) {
            throw new BusinessOutcomeException('checkout_canceled', 'Canceled checkout sessions cannot be updated.');
        }

        $token = $this->sessionStore->contextToken($metadata, $command->id);
        [$currentContext, $currentCart] = $this->cartGateway->loadCheckoutCart($token, $requestContext);
        $currentAddress = $this->storedAddress($metadata);
        $currentDestinationId = $this->sessionStore->shippingDestinationId($metadata);
        $selection = FulfillmentSelection::read(
            $this->fulfillment($command->extensions),
            null !== $currentAddress ? $currentDestinationId ?? ShopwareFulfillmentMapper::destinationId($currentAddress) : null,
            fn (): array => $this->optionIds($currentCart, $currentContext),
        );

        if ([] !== $selection->rejections) {
            return $this->open($requestContext, $currentCart, $currentContext, $command->id, $this->sessionStore->buyer($metadata), $currentAddress, null, $selection->rejections, CheckoutStatus::Incomplete, $currentDestinationId);
        }

        // Everything that can still refuse the request runs before the shipping method is switched.
        $addresses = $this->addressResolver->resolveAddresses($selection->addressSource(), $metadata, $command->payment);
        $submittedCodes = $command->discountCodes;
        [$context, $cart] = $this->cartGateway->synchronizeCheckoutCart($token, $command->lineItems, $submittedCodes ?? [], $requestContext, LocalePreference::fromCheckoutContext($command->context));
        [$context, $cart, $paymentMessages] = $this->selectPayment($command->payment, $context, $cart, $requestContext);
        [$context, $cart] = $this->selectShippingMethod($selection, $context, $cart, $requestContext);

        $this->sessionStore->saveSession($context, false, $command->buyer, $addresses['billing'], $addresses['shipping'], $command->id);
        if ($selection->carriesDestination()) {
            $this->sessionStore->saveShippingDestinationId($context, $selection->destinationId, $command->id);
            $currentDestinationId = $selection->destinationId;
        }

        return $this->open($requestContext, $cart, $context, $command->id, $command->buyer, $addresses['shipping'], $submittedCodes, $paymentMessages, destinationId: $currentDestinationId);
    }

    /**
     * Completes a checkout that is `ready_for_complete` with the one payment instrument of an
     * advertised handler, which places the order and runs its payment. A checkout that is not ready
     * answers as it stands, `incomplete` with what is missing; an instrument that is refused leaves it
     * as it was, with `payment_failed`.
     *
     * Completing a checkout whose order is placed replays it, or pays the order again while its
     * payment failed and may be retried.
     *
     * @throws ResourceNotFoundException when no checkout was created under this id
     * @throws BusinessOutcomeException  when the checkout was canceled
     */
    public function complete(CheckoutCompleteCommand $command, RequestContext $requestContext): Checkout
    {
        [$placedOrderId, $metadata] = $this->loadSession($command->id, $requestContext);
        $instrument = $command->payment->instruments[0] ?? null;

        if (null !== $placedOrderId) {
            return $this->completePlacedOrder($placedOrderId, $command->id, $metadata, $requestContext, $instrument);
        }

        if ($this->sessionStore->isCanceled($metadata)) {
            throw new BusinessOutcomeException('checkout_canceled', 'Canceled checkout sessions cannot be completed.');
        }

        [$context, $cart] = $this->cartGateway->loadCheckoutCart($this->sessionStore->contextToken($metadata, $command->id), $requestContext);
        $buyer = $this->sessionStore->buyer($metadata);
        $address = $this->storedAddress($metadata);
        $destinationId = $this->sessionStore->shippingDestinationId($metadata);
        [$status] = $this->mapper->readiness($cart, $buyer, null !== $address);

        if (CheckoutStatus::ReadyForComplete !== $status) {
            return $this->open($requestContext, $cart, $context, $command->id, $buyer, $address, destinationId: $destinationId);
        }

        $refusal = $this->paymentSelector->refusal($instrument, $requestContext);
        if (null !== $refusal) {
            return $this->open($requestContext, $cart, $context, $command->id, $buyer, $address, null, [$refusal], destinationId: $destinationId);
        }

        return $this->completer->complete($command->id, $metadata, $cart, $context, $requestContext, $status, $instrument)
            ?? $this->get($command->id, $requestContext);
    }

    /**
     * @throws ResourceNotFoundException when no checkout was created under this id
     * @throws BusinessOutcomeException  when the checkout was canceled already, or its order is placed
     */
    public function cancel(string $id, RequestContext $requestContext): Checkout
    {
        [$placedOrderId, $metadata] = $this->loadSession($id, $requestContext);

        if (null !== $placedOrderId) {
            throw new BusinessOutcomeException('checkout_immutable', 'Checkout sessions with a placed order cannot be canceled.');
        }

        if ($this->sessionStore->isCanceled($metadata)) {
            throw new BusinessOutcomeException('checkout_canceled', 'The checkout session is canceled already.');
        }

        $token = $this->sessionStore->contextToken($metadata, $id);
        $buyer = $this->sessionStore->buyer($metadata);
        [$context] = $this->cartGateway->loadCheckoutCart($token, $requestContext);
        $this->cartGateway->cancelCart($token, $requestContext);
        $this->sessionStore->saveSession($context, true, $buyer, null, null, $id);
        [, $emptyCart] = $this->cartGateway->loadCheckoutCart($token, $requestContext);

        return $this->canceled($emptyCart, $context, $id, $buyer);
    }

    /**
     * @return array{0: string|null, 1: array<string, mixed>} the id of the placed order, if any, and the session
     *
     * @throws ResourceNotFoundException when no checkout was created under this id
     * @throws UcpProtocolException      when a completion of this checkout is running and has not saved its session yet
     */
    private function loadSession(string $id, RequestContext $requestContext): array
    {
        $salesChannelId = $this->contextResolver->resolveSalesChannel($requestContext)->salesChannelId;
        // Read before the session: the completion saves the session, with the rotated context token, first.
        $placedOrderId = $this->completionStore->completedOrderId($id);
        $metadata = $this->sessionStore->load($id, $salesChannelId);

        if ([] === $metadata) {
            // Registering the guest moves the session off the id until the completion saves it again, so a
            // checkout that a completion is running for is busy rather than missing.
            $this->completer->assertNotCompleting($id, $salesChannelId);

            throw ResourceNotFoundException::forResource('checkout', $id);
        }

        return [$placedOrderId, $metadata];
    }

    /**
     * @param array<string, mixed> $metadata
     * @param list<Message>|null   $messages replaces the messages of the order's payment state
     */
    private function placed(string $orderId, string $id, array $metadata, RequestContext $requestContext, ?CompletionPaymentResult $payment = null, ?array $messages = null): Checkout
    {
        $context = $this->placedOrderContext($id, $metadata, $requestContext);
        $order = $this->orderGateway->getOrderForSalesChannelContext($orderId, $context, $metadata);

        return $this->placedCheckout($order, $id, $context, $requestContext, $payment ?? CompletionPaymentResult::ofPlacedOrder($metadata, $order), $messages);
    }

    /**
     * @param list<Message>|null $messages
     */
    private function placedCheckout(OrderEntity $order, string $id, SalesChannelContext $context, RequestContext $requestContext, CompletionPaymentResult $payment, ?array $messages = null): Checkout
    {
        return $this->mapper->toPlacedOrderCheckout(
            $order,
            $id,
            $order->getCurrency()?->getIsoCode() ?? $context->getCurrency()->getIsoCode(),
            $this->continueUrlBuilder->build($id, $context->getSalesChannelId()),
            $this->permalinkBuilder->build($order, $requestContext),
            $this->legalLinkBuilder->build($context),
            $payment,
            $messages,
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function completePlacedOrder(string $orderId, string $id, array $metadata, RequestContext $requestContext, ?PaymentInstrument $instrument): Checkout
    {
        $context = $this->placedOrderContext($id, $metadata, $requestContext);
        $order = $this->orderGateway->getOrderForSalesChannelContext($orderId, $context, $metadata);
        $payment = CompletionPaymentResult::ofPlacedOrder($metadata, $order);

        if (!$payment->canBePaidAgain()) {
            return $this->placedCheckout($order, $id, $context, $requestContext, $payment);
        }

        $refusal = $this->paymentSelector->refusal($instrument, $requestContext);
        if (null !== $refusal) {
            return $this->placedCheckout($order, $id, $context, $requestContext, $payment, [$refusal]);
        }

        return $this->completer->retryPayment($id, $orderId, $context, $requestContext, $instrument);
    }

    /**
     * The order cannot change, so only its payment can: buyer, fulfillment and discounts of the request are ignored.
     *
     * @param array<string, mixed> $metadata
     */
    private function updatePlacedOrder(string $orderId, CheckoutUpdateCommand $command, array $metadata, RequestContext $requestContext): Checkout
    {
        $context = $this->placedOrderContext($command->id, $metadata, $requestContext);
        $order = $this->orderGateway->getOrderForSalesChannelContext($orderId, $context, $metadata);
        $payment = CompletionPaymentResult::ofPlacedOrder($metadata, $order);

        // shopping/checkout "Accepted completion": an Update during `complete_in_progress` leaves the
        // checkout unchanged and answers with it and a recoverable error.
        if ($payment->buyerPays) {
            return $this->placedCheckout($order, $command->id, $context, $requestContext, $payment, [new Message(
                MessageType::Error,
                'The buyer is still paying the order. The checkout can be updated once that payment fails.',
                'payment_in_progress',
                null,
                'plain',
                MessageSeverity::Recoverable,
            )]);
        }

        if (!$payment->canBePaidAgain()) {
            throw new BusinessOutcomeException('checkout_immutable', 'Completed checkout sessions cannot be updated.');
        }

        $refusal = $this->placedOrderLineItemsRefusal($order, $command->lineItems)
            ?? $this->paymentSelector->refusalForPlacedOrder($command->payment->instruments[0] ?? null, $context, $requestContext);

        if (null !== $refusal) {
            return PaymentFailedMessage::isUnrecoverable($refusal)
                ? $this->completer->markCannotBePaidAgain($command->id, $orderId, $context, $requestContext, $refusal)
                : $this->placedCheckout($order, $command->id, $context, $requestContext, $payment, [$refusal]);
        }

        return $this->completer->markReadyToPayAgain($command->id, $orderId, $context, $requestContext);
    }

    /**
     * @param list<UcpLineItem> $requestedLineItems an empty list leaves the line items of the order as they are
     */
    private function placedOrderLineItemsRefusal(OrderEntity $order, array $requestedLineItems): ?Message
    {
        if ([] === $requestedLineItems) {
            return null;
        }

        $quantityByOrderedProductId = [];
        foreach ($order->getLineItems() ?? [] as $lineItem) {
            if (ShopwareLineItem::PRODUCT_LINE_ITEM_TYPE === $lineItem->getType()) {
                $productId = $lineItem->getReferencedId() ?? $lineItem->getIdentifier();
                $quantityByOrderedProductId[$productId] = ($quantityByOrderedProductId[$productId] ?? 0) + $lineItem->getQuantity();
            }
        }

        $quantityByRequestedProductId = [];
        foreach ($requestedLineItems as $lineItem) {
            $quantityByRequestedProductId[$lineItem->item->id] = ($quantityByRequestedProductId[$lineItem->item->id] ?? 0) + $lineItem->quantity;
        }

        ksort($quantityByOrderedProductId);
        ksort($quantityByRequestedProductId);

        if ($quantityByOrderedProductId === $quantityByRequestedProductId) {
            return null;
        }

        return new Message(
            MessageType::Error,
            'The order is placed, so only its payment can change. Send the line items of the order, or none.',
            'order_placed',
            '$.line_items',
            'plain',
            MessageSeverity::Recoverable,
        );
    }

    /**
     * The context the order was placed under: the buyer was registered as a guest then, which
     * rotated the token the checkout id stood for.
     *
     * @param array<string, mixed> $metadata
     */
    private function placedOrderContext(string $id, array $metadata, RequestContext $requestContext): SalesChannelContext
    {
        $token = $this->sessionStore->storedContextToken($metadata);
        if (null === $token) {
            throw new \LogicException(\sprintf('The session of the completed checkout "%s" does not name the context token its order was placed under.', $id));
        }

        return $this->contextResolver->resolve($token, $requestContext);
    }

    /**
     * Makes the cart and totals of an open checkout follow the payment method of the instrument the
     * request selects. An instrument that is refused leaves context and cart as they are and adds its refusal.
     *
     * @return array{0: SalesChannelContext, 1: ShopwareCart, 2: list<Message>}
     */
    private function selectPayment(?Payment $payment, SalesChannelContext $context, ShopwareCart $cart, RequestContext $requestContext): array
    {
        $instrument = $payment->instruments[0] ?? null;

        if (null === $instrument) {
            return [$context, $cart, []];
        }

        $selected = $this->paymentSelector->select($instrument, $context, $requestContext);
        if ($selected instanceof Message) {
            return [$context, $cart, [$selected]];
        }

        return [$selected, $this->cartGateway->loadCart($selected), []];
    }

    /**
     * Switches the context to the shipping method the request selected, and reloads the cart priced
     * with it.
     *
     * @return array{0: SalesChannelContext, 1: ShopwareCart}
     */
    private function selectShippingMethod(FulfillmentSelection $selection, SalesChannelContext $context, ShopwareCart $cart, RequestContext $requestContext): array
    {
        if (null === $selection->shippingMethodId) {
            return [$context, $cart];
        }

        $this->shippingOptions->select($selection->shippingMethodId, $context);

        return $this->cartGateway->loadCheckoutCart($context->getToken(), $requestContext);
    }

    /**
     * @param array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null $address
     * @param list<string>|null                                                                                   $submittedCodes
     * @param list<Message>                                                                                       $messages
     * @param string|null                                                                                         $destinationId  the `id` the platform gave the address, if any
     */
    private function open(
        RequestContext $requestContext,
        ShopwareCart $cart,
        SalesChannelContext $context,
        string $id,
        ?Buyer $buyer,
        ?array $address,
        ?array $submittedCodes = null,
        array $messages = [],
        ?CheckoutStatus $forcedStatus = null,
        ?string $destinationId = null,
    ): Checkout {
        [$status, $missing] = $this->mapper->readiness($cart, $buyer, null !== $address);
        $fulfillment = $this->fulfillmentMapper->toFulfillment($cart, $context, $address, $destinationId, $this->shippingOptions->forCart($cart, $context));
        $continuation = $this->embeddedOffer->continuation('checkout', $id, $this->continueUrlBuilder->build($id, $context->getSalesChannelId()), $requestContext);

        return $this->mapper->toCheckout(
            $cart,
            $context,
            $id,
            $forcedStatus ?? $status,
            $buyer,
            $continuation->continueUrl,
            $this->legalLinkBuilder->build($context),
            [...$missing, ...$messages],
            $submittedCodes,
            $fulfillment,
            $continuation->embedded,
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
     * @param array<string, mixed> $metadata
     *
     * @return array{street: string, zipcode: string, city: string, countryCode?: string, countryId?: string}|null
     */
    private function storedAddress(array $metadata): ?array
    {
        return $this->sessionStore->guestShippingAddress($metadata) ?? $this->sessionStore->guestAddress($metadata);
    }

    /**
     * @return list<string>
     */
    private function optionIds(ShopwareCart $cart, SalesChannelContext $context): array
    {
        return array_map(static fn (ShippingOption $option): string => $option->id, $this->shippingOptions->forCart($cart, $context));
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
