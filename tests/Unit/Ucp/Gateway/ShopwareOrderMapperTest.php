<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Media\MediaEntity;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderMapper;
use Ucp\Sdk\Domain\Common\Total;

/** @internal */
#[CoversClass(ShopwareOrderMapper::class)]
final class ShopwareOrderMapperTest extends TestCase
{
    private ShopwareOrderMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new ShopwareOrderMapper();
    }

    #[Test]
    public function testAProductLineIsReportedWithItsUnitPriceAndItsRoundedLineTotal(): void
    {
        $lineItems = $this->mapper->lineItems($this->order([$this->lineItem('line-a', 'product-a', 3, 3.33, 9.99)]), 'EUR');

        self::assertCount(1, $lineItems);
        self::assertSame('line-a', $lineItems[0]->id);
        self::assertSame('product-a', $lineItems[0]->item->id);
        self::assertSame('Product product-a', $lineItems[0]->item->title);
        self::assertSame(333, $lineItems[0]->item->price);
        self::assertSame(3, $lineItems[0]->quantity);
        self::assertSame([['subtotal', 999], ['total', 999]], array_map(static fn (Total $total): array => [$total->type, $total->amount], $lineItems[0]->totals));
    }

    #[Test]
    public function testTheCoverOfTheProductIsItsImage(): void
    {
        $line = $this->lineItem('line-a', 'product-a', 1, 5.0, 5.0);
        $cover = new MediaEntity();
        $cover->setId('media-1');
        $cover->setUrl('https://shop.test/media/a.jpg');
        $line->setCover($cover);

        $lineItems = $this->mapper->lineItems($this->order([$line]), 'EUR');

        self::assertSame('https://shop.test/media/a.jpg', $lineItems[0]->item->imageUrl);
    }

    #[Test]
    public function testAPromotionIsReportedAsAnItemsDiscountAndNotAsALineItem(): void
    {
        $order = $this->order([
            $this->lineItem('line-a', 'product-a', 1, 10.0, 10.0),
            $this->lineItem('promotion', 'promotion', 1, -1.0, -1.0),
        ], position: 9.0, total: 9.0);

        self::assertCount(1, $this->mapper->lineItems($order, 'EUR'));
        self::assertSame(
            [['subtotal', 1000], ['items_discount', -100], ['fulfillment', 0], ['tax', 0], ['total', 900]],
            array_map(static fn (Total $total): array => [$total->type, $total->amount], $this->mapper->totals($order, 'EUR')),
        );
    }

    #[Test]
    public function testTheTaxIsTheSumOfTheCalculatedTaxes(): void
    {
        $order = $this->order([$this->lineItem('line-a', 'product-a', 1, 10.0, 10.0)], taxes: new CalculatedTaxCollection([new CalculatedTax(1.0, 19.0, 5.0), new CalculatedTax(0.5, 7.0, 5.0)]));

        $totals = array_column(array_map(static fn (Total $total): array => [$total->type, $total->amount], $this->mapper->totals($order, 'EUR')), 1, 0);

        self::assertSame(150, $totals['tax']);
    }

    #[Test]
    public function testTheBuyerIsTheCustomerOfTheOrderWithThePhoneNumberOfTheBillingAddress(): void
    {
        $order = $this->order([]);
        $customer = new OrderCustomerEntity();
        $customer->setId('order-customer-1');
        $customer->setEmail('ada@example.com');
        $customer->setFirstName('Ada');
        $customer->setLastName('Lovelace');
        $order->setOrderCustomer($customer);
        $billing = new OrderAddressEntity();
        $billing->setId('billing-1');
        $billing->setPhoneNumber('+44 20 7946 0000');
        $order->setBillingAddress($billing);

        $buyer = $this->mapper->buyer($order);

        self::assertSame('ada@example.com', $buyer?->email);
        self::assertSame('Ada', $buyer->firstName);
        self::assertSame('+44 20 7946 0000', $buyer->phoneNumber);
    }

    #[Test]
    public function testAnOrderWithoutACustomerHasNoBuyer(): void
    {
        self::assertNull($this->mapper->buyer($this->order([])));
    }

    /**
     * @param list<OrderLineItemEntity> $lineItems
     */
    private function order(array $lineItems, float $position = 10.0, float $total = 10.0, ?CalculatedTaxCollection $taxes = null): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setLineItems(new OrderLineItemCollection($lineItems));
        $order->setPrice(new CartPrice($total, $total, $position, $taxes ?? new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));
        $order->setShippingCosts(new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        return $order;
    }

    private function lineItem(string $id, string $referencedId, int $quantity, float $unitPrice, float $totalPrice): OrderLineItemEntity
    {
        $lineItem = new OrderLineItemEntity();
        $lineItem->setId($id);
        $lineItem->setIdentifier($referencedId);
        $lineItem->setReferencedId($referencedId);
        $lineItem->setLabel('Product '.$referencedId);
        $lineItem->setQuantity($quantity);
        $lineItem->setPrice(new CalculatedPrice($unitPrice, $totalPrice, new CalculatedTaxCollection(), new TaxRuleCollection(), $quantity));

        return $lineItem;
    }
}
