<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryDate;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPositionCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingCost;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingCostCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractShippingCostRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\ShippingCostRouteResponse;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Gateway\ShippingOption;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareShippingOptions;

/** @internal */
#[CoversClass(ShopwareShippingOptions::class)]
final class ShopwareShippingOptionsTest extends TestCase
{
    private AbstractContextSwitchRoute&MockObject $contextSwitchRoute;

    private SalesChannelContext $context;

    private DeliveryDate $deliveryDate;

    protected function setUp(): void
    {
        $this->contextSwitchRoute = $this->createMock(AbstractContextSwitchRoute::class);
        $this->deliveryDate = new DeliveryDate(new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-12'));

        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $this->context = $this->createMock(SalesChannelContext::class);
        $this->context->method('getCurrency')->willReturn($currency);
        $this->context->method('getShippingMethod')->willReturn($this->method('standard', 'Standard'));
    }

    #[Test]
    public function testEveryMethodTheShippingCostRoutePricesIsAnOptionCheapestFirst(): void
    {
        self::requireShippingCostRoute();
        $costs = new ShippingCostCollection();
        $costs->set('express', new ShippingCost($this->price(12.95), $this->deliveryDate, $this->method('express', 'Express')));
        $costs->set('standard', new ShippingCost($this->price(4.95), $this->deliveryDate, $this->method('standard', 'Standard')));
        $shippingCostRoute = $this->createMock(AbstractShippingCostRoute::class);
        $shippingCostRoute->method('shippingCostsCart')->willReturn(new ShippingCostRouteResponse($costs));

        $options = (new ShopwareShippingOptions($this->contextSwitchRoute, $shippingCostRoute))->forCart(new Cart('cart-token'), $this->context);

        self::assertEquals([
            new ShippingOption('standard', 'Standard', 495, $this->deliveryDate->getEarliest(), $this->deliveryDate->getLatest()),
            new ShippingOption('express', 'Express', 1295, $this->deliveryDate->getEarliest(), $this->deliveryDate->getLatest()),
        ], $options);
    }

    #[Test]
    public function testWithoutTheShippingCostRouteTheContextsMethodIsTheOnlyOptionPricedByTheCart(): void
    {
        $cart = new Cart('cart-token');
        $country = new CountryEntity();
        $country->setId('country-id');
        $cart->setDeliveries(new DeliveryCollection([
            new Delivery(new DeliveryPositionCollection(), $this->deliveryDate, $this->method('standard', 'Standard'), ShippingLocation::createFromCountry($country), $this->price(4.95)),
        ]));

        $options = (new ShopwareShippingOptions($this->contextSwitchRoute))->forCart($cart, $this->context);

        self::assertEquals([new ShippingOption('standard', 'Standard', 495, $this->deliveryDate->getEarliest(), $this->deliveryDate->getLatest())], $options);
    }

    #[Test]
    public function testWithoutTheShippingCostRouteACartWithoutDeliveriesHasNoOption(): void
    {
        self::assertSame([], (new ShopwareShippingOptions($this->contextSwitchRoute))->forCart(new Cart('cart-token'), $this->context));
    }

    #[Test]
    public function testAMethodWithoutANameIsTitledByItsId(): void
    {
        self::requireShippingCostRoute();
        $costs = new ShippingCostCollection();
        $costs->set('nameless', new ShippingCost($this->price(0.0), $this->deliveryDate, $this->method('nameless', null)));
        $shippingCostRoute = $this->createMock(AbstractShippingCostRoute::class);
        $shippingCostRoute->method('shippingCostsCart')->willReturn(new ShippingCostRouteResponse($costs));

        $options = (new ShopwareShippingOptions($this->contextSwitchRoute, $shippingCostRoute))->forCart(new Cart('cart-token'), $this->context);

        self::assertSame('nameless', $options[0]->title);
    }

    #[Test]
    public function testSelectingAnotherMethodSwitchesTheContextToIt(): void
    {
        $this->contextSwitchRoute->expects($this->once())
            ->method('switchContext')
            ->with(new RequestDataBag(['shippingMethodId' => 'express']), $this->context)
            ->willReturn(new ContextTokenResponse('cart-token'));

        (new ShopwareShippingOptions($this->contextSwitchRoute))->select('express', $this->context);
    }

    #[Test]
    public function testSelectingTheContextsMethodSwitchesNothing(): void
    {
        $this->contextSwitchRoute->expects($this->never())->method('switchContext');

        (new ShopwareShippingOptions($this->contextSwitchRoute))->select('standard', $this->context);
    }

    private static function requireShippingCostRoute(): void
    {
        if (!class_exists(AbstractShippingCostRoute::class)) {
            static::markTestSkipped('The shipping cost route ships with Shopware 6.7.11.');
        }
    }

    private function method(string $id, ?string $name): ShippingMethodEntity
    {
        $method = new ShippingMethodEntity();
        $method->setId($id);
        if (null !== $name) {
            $method->setName($name);
        }

        return $method;
    }

    private function price(float $total): CalculatedPrice
    {
        return new CalculatedPrice($total, $total, new CalculatedTaxCollection(), new TaxRuleCollection());
    }
}
