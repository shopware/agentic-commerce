<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\LineItem\LineItem as ShopwareLineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Ucp\Sdk\Enum\AdjustmentStatus;
use Ucp\Sdk\Enum\CheckoutStatus;
use Ucp\Sdk\Model\Catalog\Product;
use Ucp\Sdk\Model\Checkout\Checkout;
use Ucp\Sdk\Model\Checkout\OrderConfirmation;
use Ucp\Sdk\Model\Common\Buyer;
use Ucp\Sdk\Model\Common\LineItem;
use Ucp\Sdk\Model\Common\Link;
use Ucp\Sdk\Model\Common\Message;
use Ucp\Sdk\Model\Common\MonetaryAmount;
use Ucp\Sdk\Model\Common\Money;
use Ucp\Sdk\Model\Order\Adjustment;
use Ucp\Sdk\Model\Order\OrderView;

/** @internal */
final class ShopwareDataMapper implements ShopwareDataMapperInterface
{
    /** @var list<string> the order associations this mapper reads; every order it maps is loaded with them */
    public const ORDER_ASSOCIATIONS = [
        'orderCustomer',
        'currency',
        'billingAddress',
        'lineItems.cover',
        'stateMachineState',
        'transactions.stateMachineState',
    ];

    public function toProduct(ProductEntity $product, SalesChannelContext $context, ?string $lookupInputId = null): Product
    {
        $name = $product->getTranslation('name');
        if (!\is_string($name) || '' === $name) {
            $name = $product->getName() ?: $product->getProductNumber() ?: $product->getId();
        }

        $name = $this->withVariantOptions($name, $product);

        $cover = $product->getCover();
        $imageUrl = $cover?->getMedia()?->getUrl();
        $price = $product instanceof SalesChannelProductEntity ? $product->getCalculatedPrice()->getUnitPrice() : 0.0;
        $currency = $context->getCurrency()->getIsoCode();
        $description = $this->plainDescription($product);
        $extra = [];

        if (null !== $lookupInputId) {
            $extra['variants'] = [[
                'id' => $product->getId(),
                'title' => $name,
                'description' => ['plain' => $description ?? $name],
                'price' => ['amount' => (int) round($price * 100), 'currency' => $currency],
                'inputs' => [['id' => $lookupInputId, 'match' => 'exact']],
            ]];
        }

        // Positional, as everywhere else this plugin builds an SDK model: named arguments are
        // reserved for PHP's own functions, and naming these would make the SDK's parameter names
        // part of what the exact version pin has to hold still.
        return new Product(
            $product->getId(),
            $name,
            $price,
            \is_string($imageUrl) && '' !== $imageUrl ? $imageUrl : null,
            // @phpstan-ignore-next-line argument.type -- SDK schema requires lookup inputs, but Product::$extra is typed too narrowly.
            $extra,
            $currency,
            $description,
        );
    }

    /**
     * Appends the options that distinguish this variant from its siblings.
     *
     * Variants inherit the parent's name, so a catalog of them is a list of identical titles an
     * agent cannot choose between. `variation` is the runtime field `ProductSubscriber` builds
     * from `options.group`, the same data the storefront prints next to a variant.
     */
    private function withVariantOptions(string $name, ProductEntity $product): string
    {
        $pairs = [];
        foreach ($product->getVariation() as $entry) {
            $group = $entry['group'] ?? null;
            $option = $entry['option'] ?? null;
            if (!\is_string($group) || !\is_string($option) || '' === trim($group) || '' === trim($option)) {
                continue;
            }

            $pairs[] = \sprintf('%s: %s', trim($group), trim($option));
        }

        return [] === $pairs ? $name : \sprintf('%s (%s)', $name, implode(', ', $pairs));
    }

    /**
     * Extracts a plain-text product description, translation-aware and stripped of the
     * storefront HTML, so agents receive readable copy rather than markup. Returns null
     * when the product has no description, leaving the SDK to fall back to the title.
     */
    private function plainDescription(ProductEntity $product): ?string
    {
        $description = $product->getTranslation('description');
        if (!\is_string($description) || '' === $description) {
            $description = $product->getDescription();
        }

        if (!\is_string($description) || '' === $description) {
            return null;
        }

        $plain = html_entity_decode(strip_tags($description), \ENT_QUOTES | \ENT_HTML5);
        $plain = trim(preg_replace('/\s+/', ' ', $plain) ?? $plain);

        return '' !== $plain ? $plain : null;
    }

    public function toCart(Cart $cart, SalesChannelContext $context): \Ucp\Sdk\Model\Cart\Cart
    {
        return new \Ucp\Sdk\Model\Cart\Cart(
            id: $cart->getToken() ?: $context->getToken(),
            lineItems: $this->mapShopwareLineItems($cart->getLineItems()),
            currency: $context->getCurrency()->getIsoCode(),
            totals: $this->cartMoneySummary($cart),
            messages: $this->mapCartMessages($cart),
            extra: $this->discountExtra($cart, $context),
        );
    }

    /**
     * @param list<Link>    $legalLinks
     * @param list<Message> $messages
     */
    public function toCheckout(
        Cart $cart,
        SalesChannelContext $context,
        CheckoutStatus $status,
        ?Buyer $buyer = null,
        ?string $continueUrl = null,
        ?OrderEntity $order = null,
        array $legalLinks = [],
        array $messages = [],
    ): Checkout {
        return new Checkout(
            id: $cart->getToken() ?: $context->getToken(),
            status: $status,
            currency: $context->getCurrency()->getIsoCode(),
            lineItems: $this->mapShopwareLineItems($cart->getLineItems()),
            totals: $this->cartMoneySummary($cart),
            messages: [...$this->mapCartMessages($cart), ...$messages],
            links: [
                ...(null !== $continueUrl ? [new Link('continue', $continueUrl, 'Continue checkout')] : []),
                ...$legalLinks,
            ],
            buyer: $buyer,
            continueUrl: $continueUrl,
            order: null !== $order ? new OrderConfirmation($order->getId(), $continueUrl) : null,
        );
    }

    /**
     * @param list<Link>                   $legalLinks
     * @param CompletionPaymentResult|null $payment    the state of the order's payment, null for a paid order
     * @param list<Message>|null           $messages   replaces the messages of the payment state
     */
    public function toCompletedCheckout(OrderEntity $order, string $checkoutId, string $currencyCode, ?string $continueUrl = null, ?string $orderPermalinkUrl = null, array $legalLinks = [], ?CompletionPaymentResult $payment = null, ?array $messages = null): Checkout
    {
        $payment ??= CompletionPaymentResult::completed();
        $completed = CheckoutStatus::Completed === $payment->status;
        $continueUrl = $payment->continueUrl($continueUrl);

        return new Checkout(
            id: $checkoutId,
            status: $payment->status,
            currency: $currencyCode,
            lineItems: $this->mapOrderLineItems($order),
            totals: $this->orderMoneySummary($order),
            messages: $messages ?? $payment->messages(),
            links: [
                ...($completed && null !== $continueUrl ? [new Link('order', $continueUrl, 'Order details')] : []),
                ...$legalLinks,
            ],
            buyer: $this->mapOrderBuyer($order),
            continueUrl: $continueUrl,
            // A completed checkout does not expire, so `expiresAt` is omitted.
            // `order.permalink_url` is a required, absolute URI in the UCP response
            // schema; fall back to the continue URL only when a permalink is not
            // supplied. A null permalink makes the response fail SDK validation.
            // An order whose payment is still open is not confirmed to the agent.
            order: $completed ? new OrderConfirmation($order->getId(), $orderPermalinkUrl ?? $continueUrl) : null,
        );
    }

    public function toOrderView(OrderEntity $order, ?string $permalinkUrl = null, ?string $checkoutId = null): OrderView
    {
        return new OrderView(
            id: $order->getId(),
            currency: $order->getCurrency()?->getIsoCode() ?? 'EUR',
            lineItems: $this->mapOrderLineItems($order),
            totals: $this->orderMoneySummary($order),
            messages: $this->mapOrderMessages($order),
            links: null !== $permalinkUrl ? [new Link('self', $permalinkUrl, 'Order details')] : [],
            buyer: $this->mapOrderBuyer($order),
            createdAt: $order->getCreatedAt()?->format(\DATE_ATOM),
            checkoutId: $checkoutId,
            permalinkUrl: $permalinkUrl,
            fulfillment: ['expectations' => [], 'events' => []],
            adjustments: $this->mapOrderAdjustments($order),
        );
    }

    /**
     * @return list<Message>
     *
     * @see https://github.com/agentic-commerce-alliance/ucp-php-sdk/blob/main/packages/core/resources/schema/pinned/2026-08-25/schemas/shopping/types/message_info.json
     */
    private function mapOrderMessages(OrderEntity $order): array
    {
        return match ($order->getStateMachineState()?->getTechnicalName()) {
            OrderStates::STATE_OPEN => [new Message(type: 'info', content: 'The order is open.', code: 'order_open')],
            OrderStates::STATE_IN_PROGRESS => [new Message(type: 'info', content: 'The merchant is processing this order.', code: 'order_in_progress')],
            OrderStates::STATE_COMPLETED => [new Message(type: 'info', content: 'The merchant completed this order.', code: 'order_completed')],
            default => [],
        };
    }

    /**
     * @return list<Adjustment>
     *
     * @see https://github.com/agentic-commerce-alliance/ucp-php-sdk/blob/main/packages/core/resources/schema/pinned/2026-08-25/schemas/shopping/order.json
     * @see https://github.com/agentic-commerce-alliance/ucp-php-sdk/blob/main/packages/core/resources/schema/pinned/2026-08-25/schemas/shopping/types/adjustment.json
     */
    private function mapOrderAdjustments(OrderEntity $order): array
    {
        if (OrderStates::STATE_CANCELLED !== $order->getStateMachineState()?->getTechnicalName()) {
            return [];
        }

        $occurredAt = $order->getUpdatedAt() ?? $order->getCreatedAt();
        if (null === $occurredAt) {
            return [];
        }

        return [new Adjustment(
            $order->getId().'-cancellation',
            'cancellation',
            $occurredAt->format(\DATE_ATOM),
            AdjustmentStatus::Completed,
            description: 'The merchant cancelled this order.',
        )];
    }

    /**
     * @return list<LineItem>
     */
    private function mapShopwareLineItems(LineItemCollection $lineItems): array
    {
        $payload = [];

        foreach ($lineItems as $lineItem) {
            if ($this->isDiscountLine($lineItem->getPrice()?->getUnitPrice())) {
                continue;
            }

            $label = $lineItem->getLabel() ?: ($lineItem->getReferencedId() ?? $lineItem->getId());
            $payload[] = $this->lineItem(
                $lineItem->getReferencedId() ?? $lineItem->getId(),
                $label,
                $lineItem->getPrice()?->getUnitPrice() ?? 0.0,
                $lineItem->getQuantity(),
                $lineItem->getCover()?->getUrl(),
                [
                    'type' => $lineItem->getType(),
                    'line_item_id' => $lineItem->getId(),
                ],
            );
        }

        return $payload;
    }

    /**
     * The applied-discount breakdown, in `discounts.applied[]`.
     *
     * Until now a discounted cart reported only a negative `items_discount` total, so an
     * agent could see that something had been taken off and never what: no code, no name,
     * no per-discount amount. `discount.json` models exactly that list, and the capability
     * this plugin publishes is the one that defines it, so advertising the capability while
     * withholding the breakdown was an odd place to stop.
     *
     * Shopware has no discount concept of its own here -- a promotion is a line item with a
     * negative unit price, which is the same test `isDiscountLine()` already uses to keep
     * those lines out of `lineItems`. So this reads the same lines it excludes, rather than
     * introducing a second notion of what a discount is.
     *
     * @return array<string, mixed>
     */
    private function discountExtra(Cart $cart, SalesChannelContext $context): array
    {
        $applied = [];

        foreach ($cart->getLineItems() as $lineItem) {
            $price = $lineItem->getPrice();
            if (!$this->isDiscountLine($price?->getUnitPrice())) {
                continue;
            }

            // Positive: the schema asks for the discount amount, not its effect on the
            // total, and `items_discount` already carries the sign.
            $entry = [
                'title' => $lineItem->getLabel() ?? $lineItem->getId(),
                'amount' => MonetaryAmount::fromMajorUnits(
                    abs($price?->getTotalPrice() ?? 0.0),
                    $context->getCurrency()->getIsoCode(),
                )->minorUnits,
            ];

            $code = $this->discountCode($lineItem);
            if (null !== $code) {
                $entry['code'] = $code;
            }

            // A promotion with no code was applied by a merchant rule rather than by the
            // agent, which is what `automatic` means.
            $entry['automatic'] = null === $code;

            $applied[] = $entry;
        }

        if ([] === $applied) {
            return [];
        }

        return ['discounts' => ['applied' => $applied]];
    }

    private function discountCode(ShopwareLineItem $lineItem): ?string
    {
        $code = $lineItem->getPayloadValue('code');

        return \is_string($code) && '' !== $code ? $code : null;
    }

    /**
     * Decides whether a Shopware line belongs in `totals` instead of `line_items`.
     *
     * A promotion (and a credit, and a custom negative line) carries a negative unit
     * price. UCP has no such thing: `LineItem::toArray()` emits a per-line
     * `{"type": "subtotal"}` entry, and `types/total.json` constrains `subtotal` to
     * `minimum: 0`. Emitting one therefore made the whole response fail its own
     * schema — `discount.apply` most visibly, but equally `cart.get`, `cart.update`,
     * `checkout.get` and `checkout.update` whenever a promotion sat in the cart.
     *
     * The spec models these as a negative `items_discount` total instead, which is
     * where mapDiscountTotal() puts them.
     */
    private function isDiscountLine(?float $unitPrice): bool
    {
        return null !== $unitPrice && $unitPrice < 0.0;
    }

    /**
     * @return list<LineItem>
     */
    private function mapOrderLineItems(OrderEntity $order): array
    {
        $payload = [];

        foreach ($order->getLineItems() ?? [] as $lineItem) {
            if ($this->isDiscountLine($lineItem->getPrice()?->getUnitPrice())) {
                continue;
            }

            $payload[] = $this->lineItem(
                $lineItem->getReferencedId() ?? $lineItem->getIdentifier(),
                $lineItem->getLabel(),
                $lineItem->getPrice()?->getUnitPrice() ?? 0.0,
                $lineItem->getQuantity(),
                $lineItem->getCover()?->getUrl(),
                [
                    'type' => $lineItem->getType(),
                    'line_item_id' => $lineItem->getId(),
                ],
            );
        }

        return $payload;
    }

    /**
     * Shopware's cart errors, as the three message types UCP defines.
     *
     * `types/message.json` is a oneOf over message_error, message_warning and
     * message_info, and each branch pins `type` with a `const`. A fourth spelling
     * matches no branch, so a single cart error made the WHOLE response fail
     * validation with `$ must match exactly one allowed schema` — which
     * `ShoppingOperationExecutor::response()` then turns into a server error for an
     * agent whose request was perfectly fine.
     *
     * That is not a rare shape: a successful `discount.apply` leaves
     * `promotion-discount-added` on the cart (`PromotionCartAddedInformationError`,
     * LEVEL_NOTICE, persistent), so applying a valid code failed by definition.
     *
     * Shopware's own three levels line up with UCP's three types, so the mapping is
     * the level. `getMessageKey()` stays the code: error_code, warning_code and
     * info_code are all freeform strings by specification.
     *
     * @return list<Message>
     */
    private function mapCartMessages(Cart $cart): array
    {
        $messages = [];

        foreach ($cart->getErrors() as $error) {
            $messages[] = new Message(
                type: match ($error->getLevel()) {
                    Error::LEVEL_ERROR => 'error',
                    Error::LEVEL_WARNING => 'warning',
                    default => 'info',
                },
                content: $error->getMessage(),
                // Only message_error requires a severity, and `recoverable` is the
                // honest one for a cart: the platform can change the line items or the
                // code and retry. A `requires_*` severity would contribute
                // `status: requires_escalation` and stall a checkout an agent could
                // have fixed itself.
                severity: Error::LEVEL_ERROR === $error->getLevel() ? 'recoverable' : null,
                code: $error->getMessageKey(),
            );
        }

        return $messages;
    }

    private function mapOrderBuyer(OrderEntity $order): ?Buyer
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
     * @return list<Money>
     */
    private function cartMoneySummary(Cart $cart): array
    {
        $itemsDiscount = 0.0;
        foreach ($cart->getLineItems() as $lineItem) {
            if ($this->isDiscountLine($lineItem->getPrice()?->getUnitPrice())) {
                $itemsDiscount += $lineItem->getPrice()?->getTotalPrice() ?? 0.0;
            }
        }

        return $this->moneySummary(
            $cart->getPrice()->getPositionPrice(),
            $cart->getShippingCosts()->getTotalPrice(),
            $cart->getPrice()->getTotalPrice(),
            $cart->getPrice()->getCalculatedTaxes(),
            $itemsDiscount,
        );
    }

    /**
     * @return list<Money>
     */
    private function orderMoneySummary(OrderEntity $order): array
    {
        $itemsDiscount = 0.0;
        foreach ($order->getLineItems() ?? [] as $lineItem) {
            if ($this->isDiscountLine($lineItem->getPrice()?->getUnitPrice())) {
                $itemsDiscount += $lineItem->getPrice()?->getTotalPrice() ?? 0.0;
            }
        }

        return $this->moneySummary(
            $order->getPrice()->getPositionPrice(),
            $order->getShippingCosts()->getTotalPrice(),
            $order->getPrice()->getTotalPrice(),
            $order->getPrice()->getCalculatedTaxes(),
            $itemsDiscount,
        );
    }

    /**
     * Builds the UCP totals breakdown.
     *
     * `$positionPrice` is Shopware's sum over every position, discounts included, so
     * it is already net of the promotion. UCP wants the two reported separately —
     * a non-negative `subtotal` (types/total.json: `minimum: 0`) plus a strictly
     * negative `items_discount` (`exclusiveMaximum: 0`) — so the discount is added
     * back out of the subtotal and reported on its own. `subtotal + items_discount`
     * therefore returns to `$positionPrice`.
     *
     * `items_discount` is omitted entirely when nothing was discounted: zero would
     * violate `exclusiveMaximum: 0`.
     *
     * @param CalculatedTaxCollection $taxes
     * @param float                   $itemsDiscount sum of the excluded discount lines, zero or negative
     *
     * @return list<Money>
     */
    private function moneySummary(
        float $positionPrice,
        float $shipping,
        float $total,
        iterable $taxes,
        float $itemsDiscount = 0.0,
    ): array {
        $summary = [
            new Money(type: 'subtotal', amount: $positionPrice - $itemsDiscount),
            new Money(type: 'fulfillment', amount: $shipping),
            new Money(type: 'total', amount: $total),
            new Money(type: 'tax', amount: $this->totalTax($taxes)),
        ];

        if ($itemsDiscount < 0.0) {
            $summary[] = new Money(type: 'items_discount', amount: $itemsDiscount);
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function lineItem(
        string $id,
        string $label,
        float $unitPrice,
        int $quantity,
        ?string $coverUrl,
        array $metadata,
    ): LineItem {
        return new LineItem(
            id: $id,
            title: $label,
            price: $unitPrice,
            quantity: $quantity,
            imageUrl: \is_string($coverUrl) && '' !== $coverUrl ? $coverUrl : null,
            extra: $metadata,
        );
    }

    /**
     * @param CalculatedTaxCollection $taxes
     */
    private function totalTax(iterable $taxes): float
    {
        $amount = 0.0;

        foreach ($taxes as $tax) {
            $amount += $tax->getTax();
        }

        return $amount;
    }
}
