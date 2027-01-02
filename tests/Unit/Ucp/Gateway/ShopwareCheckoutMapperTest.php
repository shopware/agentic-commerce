<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Tests\Unit\CartErrorFixture;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCartMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCheckoutMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderMapper;
use Ucp\Sdk\Domain\Cart\AppliedDiscount;
use Ucp\Sdk\Domain\Cart\Discounts;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Checkout\OrderConfirmation;
use Ucp\Sdk\Domain\Common\Buyer;
use Ucp\Sdk\Domain\Common\Link;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Domain\Common\Total;
use Ucp\Sdk\Error\MessageSeverity;

/** @internal */
#[CoversClass(ShopwareCheckoutMapper::class)]
final class ShopwareCheckoutMapperTest extends TestCase
{
    private ShopwareCheckoutMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new ShopwareCheckoutMapper(new ShopwareCartMapper(), new ShopwareOrderMapper());
    }

    #[Test]
    public function testACartWithABuyerAndAnAddressIsReadyForCompletion(): void
    {
        [$status, $messages] = $this->mapper->readiness($this->cartWithProduct(), new Buyer(email: 'ada@example.com'), true);

        self::assertSame(CheckoutStatus::ReadyForComplete, $status);
        self::assertSame([], $messages);
    }

    #[Test]
    public function testAMissingBuyerEmailKeepsTheCheckoutIncompleteAndNamesTheField(): void
    {
        [$status, $messages] = $this->mapper->readiness($this->cartWithProduct(), new Buyer(firstName: 'Ada'), true);

        self::assertSame(CheckoutStatus::Incomplete, $status);
        self::assertEquals([Message::fieldRequired('$.buyer.email', 'The buyer needs an email address before the checkout can be completed.')], $messages);
    }

    #[Test]
    public function testAMissingAddressKeepsTheCheckoutIncompleteAndNamesTheField(): void
    {
        [$status, $messages] = $this->mapper->readiness($this->cartWithProduct(), new Buyer(email: 'ada@example.com'), false);

        self::assertSame(CheckoutStatus::Incomplete, $status);
        self::assertSame(['$.fulfillment.methods[0].destinations'], array_map(static fn (Message $message): ?string => $message->path, $messages));
        self::assertSame(MessageSeverity::Recoverable, $messages[0]->severity);
    }

    #[Test]
    public function testAnEmptyCartIsIncomplete(): void
    {
        [$status, $messages] = $this->mapper->readiness(new Cart('cart-token'), new Buyer(email: 'ada@example.com'), true);

        self::assertSame(CheckoutStatus::Incomplete, $status);
        self::assertSame(['$.line_items'], array_map(static fn (Message $message): ?string => $message->path, $messages));
    }

    #[Test]
    public function testACartErrorThatBlocksTheOrderKeepsTheCheckoutIncomplete(): void
    {
        $cart = $this->cartWithProduct();
        $cart->addErrors(new CartErrorFixture(Error::LEVEL_ERROR, 'Out of stock', 'product-out-of-stock', true));

        [$status] = $this->mapper->readiness($cart, new Buyer(email: 'ada@example.com'), true);

        self::assertSame(CheckoutStatus::Incomplete, $status);
    }

    #[Test]
    public function testTheCheckoutKeepsTheIdItWasAskedFor(): void
    {
        $checkout = $this->mapper->toCheckout($this->cartWithProduct(), $this->salesChannelContext(), 'checkout-id', CheckoutStatus::Incomplete, null, null, []);

        self::assertSame('checkout-id', $checkout->id);
        self::assertSame('EUR', $checkout->currency);
    }

    #[Test]
    public function testTheCheckoutReportsTheCartsLineItemsAndTotals(): void
    {
        $checkout = $this->mapper->toCheckout($this->cartWithProduct(), $this->salesChannelContext(), 'cart-token', CheckoutStatus::Incomplete, null, null, []);

        self::assertCount(1, $checkout->lineItems);
        self::assertSame('line-1', $checkout->lineItems[0]->id);
        self::assertSame(['subtotal', 'fulfillment', 'tax', 'total'], array_map(static fn ($total): string => $total->type, $checkout->totals));
    }

    #[Test]
    public function testTheCheckoutCarriesBuyerLinksAndContinueUrl(): void
    {
        $buyer = new Buyer(email: 'ada@example.com');
        $links = [new Link('privacy_policy', 'https://shop.example/privacy')];

        $checkout = $this->mapper->toCheckout($this->cartWithProduct(), $this->salesChannelContext(), 'cart-token', CheckoutStatus::ReadyForComplete, $buyer, 'https://shop.example/checkout/cart-token', $links);

        self::assertSame($buyer, $checkout->buyer);
        self::assertSame($links, $checkout->links);
        self::assertSame('https://shop.example/checkout/cart-token', $checkout->continueUrl);
    }

    #[Test]
    public function testReadinessMessagesFollowTheCartsOwnMessages(): void
    {
        $cart = $this->cartWithProduct();
        $cart->addErrors(new CartErrorFixture(Error::LEVEL_NOTICE, 'Note', 'cart-note'));
        $missing = Message::fieldRequired('$.buyer.email', 'Email needed');

        $checkout = $this->mapper->toCheckout($cart, $this->salesChannelContext(), 'cart-token', CheckoutStatus::Incomplete, null, null, [], [$missing]);

        self::assertSame(['cart-note', 'field_required'], array_map(static fn (Message $message): ?string => $message->code, $checkout->messages));
    }

    #[Test]
    public function testACheckoutWithoutDiscountsOmitsTheDiscountsMember(): void
    {
        $checkout = $this->mapper->toCheckout($this->cartWithProduct(), $this->salesChannelContext(), 'cart-token', CheckoutStatus::Incomplete, null, null, []);

        self::assertSame([], $checkout->extensions);
    }

    #[Test]
    public function testAHeldPromotionIsReportedAsTheCheckoutDiscounts(): void
    {
        $cart = $this->cartWithProduct();
        $promotion = $this->lineItem('line-2', LineItem::PROMOTION_LINE_ITEM_TYPE, 'Summer Sale', -2.0);
        $promotion->setPayloadValue('code', 'SUMMER10');
        $cart->getLineItems()->add($promotion);

        $checkout = $this->mapper->toCheckout($cart, $this->salesChannelContext(), 'cart-token', CheckoutStatus::Incomplete, null, null, []);

        self::assertEquals(new Discounts(['SUMMER10'], [new AppliedDiscount('Summer Sale', 200, 'SUMMER10')]), $checkout->discounts);
        self::assertSame([], $checkout->extensions);
    }

    #[Test]
    public function testAnAutomaticPromotionIsFlaggedAutomatic(): void
    {
        $cart = $this->cartWithProduct();
        $cart->getLineItems()->add($this->lineItem('line-2', LineItem::PROMOTION_LINE_ITEM_TYPE, 'Summer Sale', -2.0));

        $checkout = $this->mapper->toCheckout($cart, $this->salesChannelContext(), 'cart-token', CheckoutStatus::Incomplete, null, null, []);

        self::assertEquals(new Discounts([], [new AppliedDiscount('Summer Sale', 200, automatic: true)]), $checkout->discounts);
    }

    #[Test]
    public function testARequestThatClearedTheCodesIsAnsweredWithEmptyDiscounts(): void
    {
        $checkout = $this->mapper->toCheckout($this->cartWithProduct(), $this->salesChannelContext(), 'cart-token', CheckoutStatus::Incomplete, null, null, [], [], []);

        self::assertEquals(new Discounts(), $checkout->discounts);
    }

    #[Test]
    public function testTheCheckoutOfACompletedOrderCarriesTheOrderAndItsPermalink(): void
    {
        $checkout = $this->mapper->toPlacedOrderCheckout($this->order(), 'checkout-1', 'EUR', 'https://shop.test/checkout/checkout-1', 'https://shop.test/account/order/code', [], CompletionPaymentResult::completed());

        self::assertSame(CheckoutStatus::Completed, $checkout->status);
        self::assertEquals(new OrderConfirmation('order-1', 'https://shop.test/account/order/code'), $checkout->order);
        self::assertSame('https://shop.test/checkout/checkout-1', $checkout->continueUrl);
        self::assertSame('ada@example.com', $checkout->buyer?->email);
        self::assertSame([], $checkout->messages);
        self::assertSame(['subtotal', 'fulfillment', 'tax', 'total'], array_map(static fn (Total $total): string => $total->type, $checkout->totals));
    }

    #[Test]
    public function testAnOrderWhoseBuyerHasToFinishThePaymentIsNotConfirmedAndSendsTheBuyerToTheRedirect(): void
    {
        $checkout = $this->mapper->toPlacedOrderCheckout($this->order(), 'checkout-1', 'EUR', 'https://shop.test/checkout/checkout-1', 'https://shop.test/account/order/code', [], CompletionPaymentResult::awaitsBuyer('https://psp.example/pay/1'));

        self::assertSame(CheckoutStatus::RequiresEscalation, $checkout->status);
        self::assertNull($checkout->order);
        self::assertSame('https://psp.example/pay/1', $checkout->continueUrl);
        self::assertSame(['payment_requires_buyer_input'], array_map(static fn (Message $message): ?string => $message->code, $checkout->messages));
    }

    #[Test]
    public function testTheMessagesOfARefusalReplaceTheOnesOfThePaymentState(): void
    {
        $refusal = new Message(MessageType::Error, 'Refused.', 'payment_failed', '$.payment.instruments', 'plain', MessageSeverity::Recoverable);

        $checkout = $this->mapper->toPlacedOrderCheckout($this->order(), 'checkout-1', 'EUR', null, 'https://shop.test/account/order/code', [], CompletionPaymentResult::failed(), [$refusal]);

        self::assertSame([$refusal], $checkout->messages);
        self::assertSame(CheckoutStatus::Incomplete, $checkout->status);
    }

    private function order(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setPrice(new CartPrice(10.0, 10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));
        $order->setShippingCosts(new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId('order-customer-1');
        $orderCustomer->setEmail('ada@example.com');
        $orderCustomer->setFirstName('Ada');
        $orderCustomer->setLastName('Lovelace');
        $order->setOrderCustomer($orderCustomer);

        return $order;
    }

    private function cartWithProduct(): Cart
    {
        $cart = new Cart('cart-token');
        $cart->setLineItems(new LineItemCollection([$this->lineItem('line-1', LineItem::PRODUCT_LINE_ITEM_TYPE, 'Nice Shirt', 10.0)]));
        $cart->setPrice(new CartPrice(10.0, 10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        return $cart;
    }

    private function lineItem(string $id, string $type, string $label, float $unitPrice): LineItem
    {
        $lineItem = new LineItem($id, $type, LineItem::PRODUCT_LINE_ITEM_TYPE === $type ? 'product-'.$id : null, 1);
        $lineItem->setLabel($label);
        $lineItem->setStackable(true);
        $lineItem->setPrice(new CalculatedPrice($unitPrice, $unitPrice, new CalculatedTaxCollection(), new TaxRuleCollection()));

        return $lineItem;
    }

    private function salesChannelContext(): SalesChannelContext
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getToken')->willReturn('cart-token');

        return $context;
    }
}
