<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotFoundError;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Tests\Unit\CartErrorFixture;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCartMapper;
use Ucp\Sdk\Domain\Cart\AppliedDiscount;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Domain\Common\Total;
use Ucp\Sdk\Error\MessageSeverity;

/** @internal */
final class ShopwareCartMapperTest extends TestCase
{
    private string $currency = 'EUR';

    #[Test]
    public function testAPromotionIsReportedAsAnItemsDiscountTotalInsteadOfALineItem(): void
    {
        $cart = (new ShopwareCartMapper())->toCart($this->cartWithPromotion(), $this->salesChannelContext());

        // A promotion line carries a negative unit price, and as a line item its per-line
        // `subtotal` would break `minimum: 0` in types/total.json.
        self::assertCount(1, $cart->lineItems);
        self::assertSame('Nice Shirt', $cart->lineItems[0]->item->title);
        self::assertSame(-200, $this->total($cart->totals, 'items_discount'));
    }

    #[Test]
    public function testTheTotalsAreInTheOrderAPlatformRendersThem(): void
    {
        $cart = (new ShopwareCartMapper())->toCart($this->cartWithPromotion(), $this->salesChannelContext());

        self::assertSame(
            ['subtotal', 'items_discount', 'fulfillment', 'tax', 'total'],
            array_map(static fn (Total $total): string => $total->type, $cart->totals),
        );
    }

    #[Test]
    public function testSubtotalIsReportedGrossOfTheDiscountSoTheBreakdownAddsUp(): void
    {
        $cart = (new ShopwareCartMapper())->toCart($this->cartWithPromotion(), $this->salesChannelContext());

        // Shopware's positionPrice (8.00) is already net of the promotion, so the discount is
        // added back out of the subtotal and reported separately.
        self::assertSame(1000, $this->total($cart->totals, 'subtotal'));
        self::assertSame(800, $this->total($cart->totals, 'total'));
    }

    #[Test]
    public function testACartWithoutADiscountOmitsTheItemsDiscountTotalAndTheDiscounts(): void
    {
        $cart = (new ShopwareCartMapper())->toCart($this->cartWithoutPromotion(), $this->salesChannelContext());

        // Zero would violate `exclusiveMaximum: 0`, and `applied: []` would claim discounts were
        // considered and none applied, which is a different statement from having none.
        self::assertNull($this->total($cart->totals, 'items_discount'));
        self::assertNull($cart->discounts);
    }

    #[Test]
    public function testAPromotionWithoutACodeIsAnAutomaticDiscount(): void
    {
        $cart = (new ShopwareCartMapper())->toCart($this->cartWithPromotion(), $this->salesChannelContext());

        // Positive, in minor units: the schema asks for the discount amount, and
        // `items_discount` is what carries the sign.
        self::assertEquals([new AppliedDiscount('Summer Sale', 200, null, true)], $cart->discounts?->applied);
        self::assertSame([], $cart->discounts?->codes);
    }

    #[Test]
    public function testAPromotionAppliedByCodeReportsTheCodeTheCartHolds(): void
    {
        $shopwareCart = $this->cartWithPromotion();
        $shopwareCart->getLineItems()->get('line-2')?->setPayloadValue('code', 'SUMMER10');

        $cart = (new ShopwareCartMapper())->toCart($shopwareCart, $this->salesChannelContext());

        self::assertEquals([new AppliedDiscount('Summer Sale', 200, 'SUMMER10', false)], $cart->discounts?->applied);
        self::assertSame(['SUMMER10'], $cart->discounts?->codes);
    }

    /**
     * A code Shopware refused is not in the cart, so only the request knows it was submitted;
     * the refusal itself arrives as a cart error.
     */
    #[Test]
    public function testTheSubmittedCodesAreReportedEvenWhenNoneApplied(): void
    {
        $cart = (new ShopwareCartMapper())->toCart($this->cartWithoutPromotion(), $this->salesChannelContext(), ['UNKNOWN']);

        self::assertNotNull($cart->discounts);
        self::assertSame(['UNKNOWN'], $cart->discounts->codes);
        self::assertSame([], $cart->discounts->applied);
    }

    #[Test]
    public function testARequestThatClearedTheCodesIsAnsweredWithAnEmptyCodeList(): void
    {
        $cart = (new ShopwareCartMapper())->toCart($this->cartWithoutPromotion(), $this->salesChannelContext(), []);

        self::assertNotNull($cart->discounts);
        self::assertSame([], $cart->discounts->codes);
        self::assertSame([], $cart->discounts->applied);
    }

    #[Test]
    public function testALineItemCarriesItsProductAndTotalsInMinorUnits(): void
    {
        $shopwareCart = $this->cartWithoutPromotion();
        $shopwareLineItem = $shopwareCart->getLineItems()->get('line-1');
        self::assertNotNull($shopwareLineItem);
        $shopwareLineItem->setQuantity(3);
        $shopwareLineItem->setPrice(new CalculatedPrice(10.0, 30.0, new CalculatedTaxCollection(), new TaxRuleCollection(), 3));

        $lineItem = (new ShopwareCartMapper())->toCart($shopwareCart, $this->salesChannelContext())->lineItems[0];

        self::assertSame('line-1', $lineItem->id);
        self::assertSame('product-line-1', $lineItem->item->id);
        self::assertSame(1000, $lineItem->item->price);
        self::assertSame(3, $lineItem->quantity);
        self::assertEquals([new Total('subtotal', 3000), new Total('total', 3000)], $lineItem->totals);
    }

    /**
     * A line's total is Shopware's own number. It is rounded on its own, and a price definition
     * or extension can set one that is not the unit price times the quantity, as here.
     */
    #[Test]
    public function testALineTotalIsShopwaresTotalPriceNotTheRoundedUnitPriceTimesTheQuantity(): void
    {
        $shopwareCart = $this->cartWithoutPromotion();
        $shopwareLineItem = $shopwareCart->getLineItems()->get('line-1');
        self::assertNotNull($shopwareLineItem);
        $shopwareLineItem->setQuantity(3);
        $shopwareLineItem->setPrice(new CalculatedPrice(10.0, 25.0, new CalculatedTaxCollection(), new TaxRuleCollection(), 3));

        $lineItem = (new ShopwareCartMapper())->toCart($shopwareCart, $this->salesChannelContext())->lineItems[0];

        self::assertSame(1000, $lineItem->item->price);
        self::assertEquals([new Total('subtotal', 2500), new Total('total', 2500)], $lineItem->totals);
    }

    #[Test]
    public function testAmountsFollowTheCurrencyExponent(): void
    {
        $this->currency = 'JPY';

        $cart = (new ShopwareCartMapper())->toCart($this->cartWithoutPromotion(), $this->salesChannelContext());

        self::assertSame('JPY', $cart->currency);
        self::assertSame(10, $cart->lineItems[0]->item->price);
        self::assertSame(10, $this->total($cart->totals, 'total'));
    }

    #[Test]
    public function testTheTaxTotalSumsEveryCalculatedTax(): void
    {
        $shopwareCart = $this->cartWithoutPromotion();
        $shopwareCart->setPrice(new CartPrice(8.4, 10.0, 10.0, new CalculatedTaxCollection([
            new CalculatedTax(1.0, 19.0, 6.0),
            new CalculatedTax(0.6, 7.0, 4.0),
        ]), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        $cart = (new ShopwareCartMapper())->toCart($shopwareCart, $this->salesChannelContext());

        self::assertSame(160, $this->total($cart->totals, 'tax'));
    }

    #[Test]
    #[DataProvider('cartErrorLevels')]
    public function testCartErrorsAreMappedToTheThreeMessageTypesTheProtocolDefines(int $level, Message $expected): void
    {
        $shopwareCart = $this->cartWithoutPromotion();
        $shopwareCart->addErrors(new CartErrorFixture($level, 'Discount Summer Sale has been added', 'promotion-discount-added'));

        $cart = (new ShopwareCartMapper())->toCart($shopwareCart, $this->salesChannelContext());

        self::assertEquals([$expected], $cart->messages);
    }

    #[Test]
    public function testAnUnknownDiscountCodeIsAWarningThatNamesTheCodeInTheCodeList(): void
    {
        $shopwareCart = $this->cartWithoutPromotion();
        $shopwareCart->addErrors(new PromotionNotFoundError('NO-SUCH-CODE'));

        $cart = (new ShopwareCartMapper())->toCart($shopwareCart, $this->salesChannelContext(), ['NO-SUCH-CODE']);

        self::assertCount(1, $cart->messages);
        self::assertSame(MessageType::Warning, $cart->messages[0]->type);
        self::assertSame('discount_code_invalid', $cart->messages[0]->code);
        self::assertSame('$.discounts.codes[0]', $cart->messages[0]->path);
    }

    /**
     * @return iterable<string, array{int, Message}>
     */
    public static function cartErrorLevels(): iterable
    {
        yield 'notice' => [Error::LEVEL_NOTICE, new Message(MessageType::Info, 'Discount Summer Sale has been added', 'promotion-discount-added')];
        yield 'warning' => [Error::LEVEL_WARNING, new Message(MessageType::Warning, 'Discount Summer Sale has been added', 'promotion-discount-added')];
        // Only an error carries a severity.
        yield 'error' => [Error::LEVEL_ERROR, new Message(MessageType::Error, 'Discount Summer Sale has been added', 'promotion-discount-added', null, 'plain', MessageSeverity::Recoverable)];
    }

    /**
     * @param list<Total> $totals
     */
    private function total(array $totals, string $type): ?int
    {
        foreach ($totals as $total) {
            if ($total->type === $type) {
                return $total->amount;
            }
        }

        return null;
    }

    private function cartWithPromotion(): Cart
    {
        $cart = $this->cartWithoutPromotion();
        $cart->getLineItems()->add($this->cartLineItem('line-2', LineItem::PROMOTION_LINE_ITEM_TYPE, 'Summer Sale', -2.0));

        // positionPrice sums every position, the promotion included.
        $cart->setPrice(new CartPrice(8.0, 8.0, 8.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        return $cart;
    }

    private function cartWithoutPromotion(): Cart
    {
        $cart = new Cart('cart-token');
        $cart->setLineItems(new LineItemCollection([
            $this->cartLineItem('line-1', LineItem::PRODUCT_LINE_ITEM_TYPE, 'Nice Shirt', 10.0),
        ]));
        $cart->setPrice(new CartPrice(10.0, 10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        return $cart;
    }

    private function cartLineItem(string $id, string $type, string $label, float $unitPrice): LineItem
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
        $currency->setIsoCode($this->currency);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getToken')->willReturn('cart-token');

        return $context;
    }
}
