<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Cart\Cart as ShopwareCart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartDeleteRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemAddRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemRemoveRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemUpdateRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartLoadRoute;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductListRoute;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Cart\CartSessionStore;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedSessionOffer;
use Swag\AgenticCommerce\Ucp\SalesChannel\LocalePreference;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Symfony\Component\HttpFoundation\Request;
use Ucp\Sdk\Domain\Cart\Cart;
use Ucp\Sdk\Domain\Common\LineItem as UcpLineItem;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Error\BusinessOutcomeException;
use Ucp\Sdk\Error\MessageSeverity;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
#[Package('checkout')]
final class ShopwareCartGateway
{
    /**
     * How many variants of one refused parent the error lists. A retry needs a usable choice,
     * not the whole variant tree; an error naming fifty ids is one the agent has to parse
     * before it can act on it.
     */
    private const VARIANTS_LISTED_PER_PARENT = 10;

    public function __construct(
        private readonly SalesChannelContextResolver $contextResolver,
        private readonly AbstractCartLoadRoute $cartLoadRoute,
        private readonly AbstractCartItemAddRoute $cartItemAddRoute,
        private readonly AbstractCartItemUpdateRoute $cartItemUpdateRoute,
        private readonly AbstractCartItemRemoveRoute $cartItemRemoveRoute,
        private readonly AbstractCartDeleteRoute $cartDeleteRoute,
        private readonly ShopwareCartMapper $mapper,
        private readonly ShopwareVersionDetector $versionDetector,
        private readonly CartSessionStore $cartSessions,
        private readonly AbstractProductListRoute $productListRoute,
        private readonly EmbeddedSessionOffer $embeddedOffer,
    ) {
    }

    /**
     * @param list<UcpLineItem> $lineItems
     * @param list<string>|null $discountCodes null when the request carried no `discounts.codes`
     *
     * @throws BusinessOutcomeException when a requested product did not end up in the cart
     */
    public function createCart(string $token, array $lineItems, ?array $discountCodes, RequestContext $requestContext, ?LocalePreference $preference = null): Cart
    {
        $context = $this->contextResolver->resolve($token, $requestContext, $preference);
        $cart = $this->synchronize($context, $lineItems, $discountCodes);
        $this->cartSessions->register($context);

        return $this->openCart($cart, $context, $discountCodes, $requestContext);
    }

    /**
     * @throws ResourceNotFoundException when no UCP cart was ever created under this id
     */
    public function getCart(string $token, RequestContext $requestContext): Cart
    {
        $context = $this->contextResolver->resolve($token, $requestContext);
        $this->requireKnownCart($token, $context);

        return $this->openCart($this->loadCart($context), $context, null, $requestContext);
    }

    /**
     * @param list<UcpLineItem> $lineItems
     * @param list<string>|null $discountCodes null keeps the codes the cart holds, [] clears them
     *
     * @throws ResourceNotFoundException when no UCP cart was ever created under this id
     * @throws BusinessOutcomeException  when a requested product did not end up in the cart
     */
    public function updateCart(string $token, array $lineItems, ?array $discountCodes, RequestContext $requestContext, ?LocalePreference $preference = null): Cart
    {
        $context = $this->contextResolver->resolve($token, $requestContext);
        $this->requireKnownCart($token, $context);
        // Only now, so a token nobody handed out gets nothing stored.
        if (null !== $preference && !$preference->isEmpty()) {
            $context = $this->contextResolver->resolve($token, $requestContext, $preference);
        }
        $cart = $this->synchronize($context, $lineItems, $discountCodes);

        return $this->openCart($cart, $context, $discountCodes, $requestContext);
    }

    /**
     * @throws ResourceNotFoundException when no UCP cart was ever created under this id
     */
    public function cancelCart(string $token, RequestContext $requestContext): Cart
    {
        $context = $this->contextResolver->resolve($token, $requestContext);
        $this->requireKnownCart($token, $context);
        $cart = $this->loadCart($context);

        if ($cart->getLineItems()->count() > 0) {
            $this->cartDeleteRoute->delete($context);
        }

        return $this->mapper->toCart($this->loadCart($context), $context);
    }

    /**
     * @return array{0: SalesChannelContext, 1: ShopwareCart}
     */
    public function loadCheckoutCart(string $token, RequestContext $requestContext): array
    {
        $context = $this->contextResolver->resolve($token, $requestContext);

        return [$context, $this->loadCart($context)];
    }

    /**
     * @param list<UcpLineItem> $lineItems
     * @param list<string>      $discountCodes
     *
     * @return array{0: SalesChannelContext, 1: ShopwareCart}
     */
    public function synchronizeCheckoutCart(string $token, array $lineItems, array $discountCodes, RequestContext $requestContext, ?LocalePreference $preference = null): array
    {
        $context = $this->contextResolver->resolve($token, $requestContext, $preference);
        $cart = $this->synchronize($context, $lineItems, $discountCodes);

        return [$context, $cart];
    }

    /**
     * `discounts.codes` replaces the codes submitted before, and an empty list clears them. A
     * request without it leaves the promotions alone, so `$discountCodes` is then null.
     *
     * @param list<UcpLineItem> $desiredLineItems
     * @param list<string>|null $discountCodes
     */
    private function synchronize(SalesChannelContext $context, array $desiredLineItems, ?array $discountCodes): ShopwareCart
    {
        $cart = $this->loadCart($context);
        $productIds = [];
        $lineItemsByReferencedId = [];

        foreach ($cart->getLineItems() as $lineItem) {
            $referencedId = $lineItem->getReferencedId() ?? $lineItem->getId();
            $lineItemsByReferencedId[$referencedId] = $lineItem;
        }

        $removeIds = [];
        $updatePayload = [];
        $addItems = [];

        foreach ($desiredLineItems as $item) {
            $productId = $item->item->id;
            $productIds[] = $productId;

            $existing = $lineItemsByReferencedId[$productId] ?? null;
            if ($existing instanceof LineItem) {
                if ($existing->getQuantity() !== $item->quantity) {
                    $updatePayload[] = [
                        'id' => $existing->getId(),
                        'quantity' => $item->quantity,
                    ];
                }

                continue;
            }

            $addItems[] = [
                'id' => $productId,
                'type' => LineItem::PRODUCT_LINE_ITEM_TYPE,
                'referencedId' => $productId,
                'quantity' => $item->quantity,
            ];
        }

        foreach ($lineItemsByReferencedId as $referencedId => $lineItem) {
            if (LineItem::PRODUCT_LINE_ITEM_TYPE !== $lineItem->getType()) {
                continue;
            }

            if (!\in_array($referencedId, $productIds, true)) {
                $removeIds[] = $lineItem->getId();
            }
        }

        if (null !== $discountCodes) {
            $promotionCodes = array_values(array_unique(array_filter($discountCodes, static fn (string $code): bool => '' !== $code)));
            foreach ($lineItemsByReferencedId as $lineItem) {
                if (LineItem::PROMOTION_LINE_ITEM_TYPE !== $lineItem->getType()) {
                    continue;
                }

                $code = $lineItem->getReferencedId() ?? '';
                if ('' === $code || \in_array($code, $promotionCodes, true)) {
                    continue;
                }

                $removeIds[] = $lineItem->getId();
            }

            $presentPromotionCodes = [];
            foreach ($lineItemsByReferencedId as $lineItem) {
                if (LineItem::PROMOTION_LINE_ITEM_TYPE === $lineItem->getType() && null !== $lineItem->getReferencedId()) {
                    $presentPromotionCodes[] = $lineItem->getReferencedId();
                }
            }

            foreach ($promotionCodes as $code) {
                if (\in_array($code, $presentPromotionCodes, true)) {
                    continue;
                }

                $addItems[] = [
                    'id' => $this->promotionLineItemId($code),
                    'type' => LineItem::PROMOTION_LINE_ITEM_TYPE,
                    'referencedId' => $code,
                    'quantity' => 1,
                ];
            }
        }

        if ([] !== $removeIds) {
            $cart = $this->cartItemRemoveRoute->remove(new Request(['ids' => $removeIds]), $cart, $context)->getCart();
        }

        if ([] !== $updatePayload) {
            $cart = $this->cartItemUpdateRoute->change(new Request([], ['items' => $updatePayload]), $cart, $context)->getCart();
        }

        if ([] !== $addItems) {
            $cart = $this->cartItemAddRoute->add(new Request([], ['items' => $addItems]), $cart, $context, null)->getCart();
        }

        $this->assertRequestedProductsArePresent($cart, $desiredLineItems, $context);

        return $cart;
    }

    /**
     * Shopware drops a line item it cannot resolve and says nothing about it.
     *
     * A product that is not purchasable -- the parent of a variant product is the ordinary case --
     * is removed during cart calculation without an error on the cart, so the agent received
     * `201 Created`, `status: success`, no messages, and a cart with nothing in it. Silence is the
     * worst answer here: an agent has no way to tell "you asked for something unbuyable" from
     * "your order is fine", and the next call it makes is checkout.
     *
     * @param list<UcpLineItem> $desiredLineItems
     *
     * @throws BusinessOutcomeException when a requested product did not end up in the cart
     */
    private function assertRequestedProductsArePresent(
        ShopwareCart $cart,
        array $desiredLineItems,
        SalesChannelContext $context,
    ): void {
        $present = [];
        foreach ($cart->getLineItems() as $lineItem) {
            if (LineItem::PRODUCT_LINE_ITEM_TYPE === $lineItem->getType()) {
                $present[$lineItem->getReferencedId() ?? $lineItem->getId()] = true;
            }
        }

        $missing = [];
        foreach ($desiredLineItems as $index => $item) {
            if (!isset($present[$item->item->id]) && !\in_array($item->item->id, $missing, true)) {
                $missing[$index] = $item->item->id;
            }
        }

        if ([] === $missing) {
            return;
        }

        $alternatives = $this->purchasableVariantsOf(array_values($missing), $context);

        // One message per refused line, each pointing at its own line item.
        $messages = [];
        foreach ($missing as $index => $id) {
            $messages[] = new Message(
                MessageType::Error,
                \sprintf(
                    '"%s" could not be added.%s',
                    $id,
                    isset($alternatives[$id])
                        ? \sprintf(' It is the parent of a variant product; buy one of its variants instead: %s.', implode(', ', $alternatives[$id]))
                        : ' The product is not purchasable in this sales channel.',
                ),
                'item_unavailable',
                \sprintf('$.line_items[%d].item.id', $index),
                'plain',
                MessageSeverity::Recoverable,
            );
        }

        throw BusinessOutcomeException::withMessages($messages);
    }

    /**
     * The buyable variants of any requested id that turns out to be a parent, so the agent can
     * retry with a real one rather than discovering the catalog a second time.
     *
     * Bounded per parent, not globally: a single limit is spent in id order, so one wide product
     * would starve the other refused parents -- and a parent with no entry here is reported as
     * "not purchasable", which is false. Any parent the window missed is asked for on its own.
     *
     * @param list<string> $ids
     *
     * @return array<string, list<string>> parent id => variant ids
     */
    private function purchasableVariantsOf(array $ids, SalesChannelContext $context): array
    {
        $criteria = $this->variantsCriteria($ids);
        $criteria->setLimit(\count($ids) * self::VARIANTS_LISTED_PER_PARENT);

        $variants = [];
        foreach ($this->productListRoute->load($criteria, $context)->getProducts() as $variant) {
            $parentId = $variant->getParentId();
            if (null === $parentId || \count($variants[$parentId] ?? []) >= self::VARIANTS_LISTED_PER_PARENT) {
                continue;
            }

            $variants[$parentId][] = $variant->getId();
        }

        foreach ($ids as $id) {
            if (isset($variants[$id])) {
                continue;
            }

            $criteria = $this->variantsCriteria([$id]);
            $criteria->setLimit(self::VARIANTS_LISTED_PER_PARENT);
            foreach ($this->productListRoute->load($criteria, $context)->getProducts() as $variant) {
                $variants[$id][] = $variant->getId();
            }
        }

        return $variants;
    }

    /**
     * @param list<string> $ids
     */
    private function variantsCriteria(array $ids): Criteria
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('parentId', $ids));
        $criteria->addSorting(new FieldSorting('parentId'), new FieldSorting('id'));

        return $criteria;
    }

    /**
     * @throws ResourceNotFoundException when no UCP cart was ever created under this id
     */
    private function requireKnownCart(string $token, SalesChannelContext $context): void
    {
        if ($this->cartSessions->isKnown($context)) {
            return;
        }

        throw ResourceNotFoundException::forResource('cart', $token);
    }

    /**
     * A cart that is still open continues on the embedded cart page when the sales channel serves
     * it; a cart has no redirect `continue_url` of its own.
     *
     * @param list<string>|null $discountCodes
     */
    private function openCart(ShopwareCart $cart, SalesChannelContext $context, ?array $discountCodes, RequestContext $requestContext): Cart
    {
        // The id ShopwareCartMapper gives the cart.
        $continuation = $this->embeddedOffer->continuation('cart', $cart->getToken() ?: $context->getToken(), null, $requestContext);

        return $this->mapper->toCart($cart, $context, $discountCodes, $continuation->continueUrl, $continuation->embedded);
    }

    public function loadCart(SalesChannelContext $context): ShopwareCart
    {
        return $this->cartLoadRoute->load(new Request(['token' => $context->getToken()]), $context)->getCart();
    }

    private function promotionLineItemId(string $code): string
    {
        $uniqueKey = 'promotion-'.$code;

        // Shopware 6.5 still accepts the human-readable promotion key here.
        // 6.6+ normalizes promotion line-item ids to hex UUIDs derived from that key.
        if (version_compare($this->versionDetector->currentVersion(), '6.6.0.0', '<')) {
            return $uniqueKey;
        }

        return \Shopware\Core\Framework\Uuid\Uuid::fromStringToHex($uniqueKey);
    }
}
