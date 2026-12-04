<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRouteResponse;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractOrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\OrderRouteResponse;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderGateway;
use Symfony\Component\HttpFoundation\Request;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Error\ResourceNotFoundException;

/** @internal */
#[CoversClass(ShopwareOrderGateway::class)]
final class ShopwareOrderGatewayTest extends TestCase
{
    private const ORDER_ID = '00000000000000000000000000000001';

    private AbstractCartOrderRoute&MockObject $cartOrderRoute;

    private AbstractOrderRoute&MockObject $orderRoute;

    private ShopwareOrderGateway $gateway;

    protected function setUp(): void
    {
        $this->cartOrderRoute = $this->createMock(AbstractCartOrderRoute::class);
        $this->orderRoute = $this->createMock(AbstractOrderRoute::class);
        $this->gateway = new ShopwareOrderGateway(
            $this->cartOrderRoute,
            $this->orderRoute,
            new CheckoutSessionStore($this->createMock(\Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister::class)),
        );
    }

    #[Test]
    public function testThePlacedOrderIsTheOneTheOrderRouteWrote(): void
    {
        $order = $this->order();
        $cart = new Cart('cart-token');
        $context = $this->createMock(SalesChannelContext::class);
        $this->cartOrderRoute->expects(static::once())->method('order')->with($cart, $context)->willReturn(new CartOrderRouteResponse($order));

        self::assertSame($order, $this->gateway->placeOrder($cart, $context));
    }

    #[Test]
    public function testThePresentedInstrumentReachesThePaymentHandlerThroughTheRequestData(): void
    {
        $this->cartOrderRoute->expects(static::once())->method('order')->willReturnCallback(
            function (Cart $cart, SalesChannelContext $context, RequestDataBag $data): CartOrderRouteResponse {
                self::assertSame(['ucpPaymentInstrument' => ['handlerId' => 'com.shopware.invoice', 'type' => 'invoice', 'credential' => null, 'billingAddress' => null]], $data->all());

                return new CartOrderRouteResponse($this->order());
            },
        );

        $this->gateway->placeOrder(new Cart('cart-token'), $this->createMock(SalesChannelContext::class), new PaymentInstrument('instrument-1', 'com.shopware.invoice', 'invoice'));
    }

    #[Test]
    public function testACustomerReadsTheirOrderThroughTheOrderRoute(): void
    {
        $order = $this->order();
        $context = $this->contextOfCustomer(true);
        $this->orderRoute->expects(static::once())->method('load')->willReturnCallback(
            static function (Request $request, SalesChannelContext $context, Criteria $criteria) use ($order): OrderRouteResponse {
                self::assertSame([self::ORDER_ID], $criteria->getIds());
                self::assertSame([], $request->query->all());

                return new OrderRouteResponse(new EntitySearchResult('order', 1, new OrderCollection([$order]), null, $criteria, Context::createDefaultContext()));
            },
        );

        self::assertSame($order, $this->gateway->getOrderForSalesChannelContext(self::ORDER_ID, $context));
    }

    #[Test]
    public function testAGuestReadsTheOrderOfTheirCheckoutWithTheEmailPostcodeAndDeepLinkCodeOfTheSession(): void
    {
        $order = $this->order();
        $this->orderRoute->expects(static::once())->method('load')->willReturnCallback(
            static function (Request $request, SalesChannelContext $context, Criteria $criteria) use ($order): OrderRouteResponse {
                self::assertSame(['email' => 'ada@example.com', 'zipcode' => 'SW1A 1AA'], $request->query->all());
                $filters = array_filter($criteria->getFilters(), static fn ($filter): bool => $filter instanceof EqualsFilter && 'order.deepLinkCode' === $filter->getField());
                self::assertCount(1, $filters);

                return new OrderRouteResponse(new EntitySearchResult('order', 1, new OrderCollection([$order]), null, $criteria, Context::createDefaultContext()));
            },
        );
        $metadata = [
            'orderId' => self::ORDER_ID,
            'orderDeepLinkCode' => 'deep-link-code',
            'buyer' => ['email' => 'ada@example.com'],
            'guestAddress' => ['street' => '1 Test Street', 'zipcode' => 'SW1A 1AA', 'city' => 'London'],
        ];

        self::assertSame($order, $this->gateway->getOrderForSalesChannelContext(self::ORDER_ID, $this->contextOfCustomer(false), $metadata));
    }

    #[Test]
    public function testAGuestCannotReadAnOrderTheirSessionDidNotPlace(): void
    {
        $this->orderRoute->expects(static::never())->method('load');

        $this->expectException(ResourceNotFoundException::class);

        $this->gateway->getOrderForSalesChannelContext(self::ORDER_ID, $this->contextOfCustomer(false), ['orderId' => 'another-order', 'orderDeepLinkCode' => 'code']);
    }

    #[Test]
    public function testAGuestWithoutTheSessionOfTheirCheckoutCannotReadAnOrder(): void
    {
        $this->expectException(ResourceNotFoundException::class);

        $this->gateway->getOrderForSalesChannelContext(self::ORDER_ID, $this->contextOfCustomer(false));
    }

    #[Test]
    public function testAnOrderTheRouteDoesNotFindIsNotFound(): void
    {
        $this->orderRoute->method('load')->willReturnCallback(
            static fn (Request $request, SalesChannelContext $context, Criteria $criteria): OrderRouteResponse => new OrderRouteResponse(new EntitySearchResult('order', 0, new OrderCollection(), null, $criteria, Context::createDefaultContext())),
        );

        $this->expectException(ResourceNotFoundException::class);

        $this->gateway->getOrderForSalesChannelContext(self::ORDER_ID, $this->contextOfCustomer(true));
    }

    private function order(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);

        return $order;
    }

    private function contextOfCustomer(bool $loggedIn): SalesChannelContext
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn($loggedIn ? new CustomerEntity() : null);

        return $context;
    }
}
