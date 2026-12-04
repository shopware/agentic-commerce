<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryDate;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPosition;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPositionCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Gateway\ShippingOption;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareFulfillmentMapper;

/** @internal */
#[CoversClass(ShopwareFulfillmentMapper::class)]
final class ShopwareFulfillmentMapperTest extends TestCase
{
    private const ADDRESS = ['street' => '1 Test Street', 'zipcode' => 'SW1A 1AA', 'city' => 'London', 'countryCode' => 'GB'];

    private ShopwareFulfillmentMapper $mapper;

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $this->mapper = new ShopwareFulfillmentMapper();

        $standard = new ShippingMethodEntity();
        $standard->setId('standard');
        $this->context = $this->createMock(SalesChannelContext::class);
        $this->context->method('getShippingMethod')->willReturn($standard);
    }

    #[Test]
    public function testTheDeliveredLineItemsShipToTheAddressWithTheContextsMethodSelected(): void
    {
        $cart = $this->cartDelivering(['shirt', 'pants'], ['shirt', 'pants']);
        $options = [
            new ShippingOption('standard', 'Standard', 495, new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-12')),
            new ShippingOption('express', 'Express', 1295),
        ];

        $fulfillment = $this->mapper->toFulfillment($cart, $this->context, self::ADDRESS, 'dest_home', $options);

        self::assertSame(['methods' => [[
            'id' => 'shipping',
            'type' => 'shipping',
            'line_item_ids' => ['shirt', 'pants'],
            'selected_destination_id' => 'dest_home',
            'destinations' => [[
                'type' => 'shipping_address',
                'id' => 'dest_home',
                'street_address' => '1 Test Street',
                'address_locality' => 'London',
                'postal_code' => 'SW1A 1AA',
                'address_country' => 'GB',
            ]],
            'groups' => [[
                'id' => 'shipping',
                'line_item_ids' => ['shirt', 'pants'],
                'selected_option_id' => 'standard',
                'options' => [
                    [
                        'id' => 'standard',
                        'title' => 'Standard',
                        'totals' => [['type' => 'total', 'amount' => 495]],
                        'earliest_fulfillment_time' => (new \DateTimeImmutable('2026-12-10'))->format(\DATE_ATOM),
                        'latest_fulfillment_time' => (new \DateTimeImmutable('2026-12-12'))->format(\DATE_ATOM),
                    ],
                    ['id' => 'express', 'title' => 'Express', 'totals' => [['type' => 'total', 'amount' => 1295]]],
                ],
            ]],
        ]]], $fulfillment);
    }

    #[Test]
    public function testWithoutAnAddressTheMethodHasNoDestination(): void
    {
        $fulfillment = $this->mapper->toFulfillment($this->cartDelivering(['shirt'], ['shirt']), $this->context, null, null, []);

        self::assertSame(['id', 'type', 'line_item_ids', 'groups'], array_keys($fulfillment['methods'][0]));
    }

    #[Test]
    public function testAnAddressWithoutAPlatformIdGetsAnIdDerivedFromIt(): void
    {
        $fulfillment = $this->mapper->toFulfillment($this->cartDelivering(['shirt'], ['shirt']), $this->context, self::ADDRESS, null, []);

        self::assertSame(ShopwareFulfillmentMapper::destinationId(self::ADDRESS), $fulfillment['methods'][0]['selected_destination_id']);
        self::assertSame(ShopwareFulfillmentMapper::destinationId(self::ADDRESS), $fulfillment['methods'][0]['destinations'][0]['id']);
        self::assertNotSame(ShopwareFulfillmentMapper::destinationId(self::ADDRESS), ShopwareFulfillmentMapper::destinationId(['city' => 'Paris'] + self::ADDRESS));
    }

    #[Test]
    public function testALineItemShopwareDoesNotDeliverIsInNoMethod(): void
    {
        $fulfillment = $this->mapper->toFulfillment($this->cartDelivering(['shirt', 'ebook'], ['shirt']), $this->context, null, null, []);

        self::assertSame(['shirt'], $fulfillment['methods'][0]['line_item_ids']);
    }

    #[Test]
    public function testAContainerIsDeliveredWhenOneOfItsChildrenIs(): void
    {
        $bundle = new LineItem('bundle', LineItem::CONTAINER_LINE_ITEM);
        $bundle->addChild(new LineItem('bundle-part', LineItem::PRODUCT_LINE_ITEM_TYPE, 'part'));
        $cart = $this->cartDelivering([], ['bundle-part']);
        $cart->add($bundle);

        $fulfillment = $this->mapper->toFulfillment($cart, $this->context, null, null, []);

        self::assertSame(['bundle'], $fulfillment['methods'][0]['line_item_ids']);
    }

    #[Test]
    public function testACartWithoutDeliveriesHasNoMethod(): void
    {
        self::assertSame(['methods' => []], $this->mapper->toFulfillment($this->cartDelivering(['ebook'], []), $this->context, self::ADDRESS, null, []));
    }

    #[Test]
    public function testNoOptionIsSelectedWhenTheContextsMethodIsNotOffered(): void
    {
        $fulfillment = $this->mapper->toFulfillment($this->cartDelivering(['shirt'], ['shirt']), $this->context, null, null, [new ShippingOption('express', 'Express', 1295)]);

        self::assertArrayNotHasKey('selected_option_id', $fulfillment['methods'][0]['groups'][0]);
    }

    /**
     * @param list<string> $lineItemIds
     * @param list<string> $deliveredIds
     */
    private function cartDelivering(array $lineItemIds, array $deliveredIds): Cart
    {
        $cart = new Cart('cart-token');
        foreach ($lineItemIds as $id) {
            $cart->add(new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE, $id));
        }

        if ([] === $deliveredIds) {
            return $cart;
        }

        $price = new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection());
        $date = new DeliveryDate(new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-12'));
        $positions = new DeliveryPositionCollection();
        foreach ($deliveredIds as $id) {
            $positions->add(new DeliveryPosition($id, new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE, $id), 1, $price, $date));
        }

        $country = new CountryEntity();
        $country->setId('country-id');
        $cart->setDeliveries(new DeliveryCollection([
            new Delivery($positions, $date, new ShippingMethodEntity(), ShippingLocation::createFromCountry($country), $price),
        ]));

        return $cart;
    }
}
