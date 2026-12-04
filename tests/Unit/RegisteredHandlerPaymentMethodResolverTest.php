<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentException;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\RegisteredHandlerPaymentMethodResolver;
use Swag\AgenticCommerce\Ucp\Payment\SalesChannelPaymentMethods;
use Swag\AgenticCommerce\Ucp\Payment\ShopwarePaymentHandlerInterface;
use Symfony\Component\HttpFoundation\Request;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Provider\PaymentHandlerInterface;

/** @internal */
#[CoversClass(RegisteredHandlerPaymentMethodResolver::class)]
final class RegisteredHandlerPaymentMethodResolverTest extends TestCase
{
    private const HANDLER_ID = 'com.shopware.invoice';
    private const PAYMENT_METHOD_ID = '00000000000000000000000000000001';
    private const SALES_CHANNEL_ID = '00000000000000000000000000000002';

    private ShopwarePaymentHandlerInterface&MockObject $paymentHandler;

    private AbstractPaymentMethodRoute&MockObject $paymentMethodRoute;

    private RegisteredHandlerPaymentMethodResolver $resolver;

    protected function setUp(): void
    {
        $this->paymentHandler = $this->createMock(ShopwarePaymentHandlerInterface::class);
        $this->paymentHandler->method('supports')->willReturnCallback(static fn (PaymentInstrument $instrument): bool => self::HANDLER_ID === $instrument->handlerId);
        $this->paymentMethodRoute = $this->createMock(AbstractPaymentMethodRoute::class);
        $this->resolver = new RegisteredHandlerPaymentMethodResolver(
            [$this->createMock(PaymentHandlerInterface::class), $this->paymentHandler],
            new SalesChannelPaymentMethods($this->createMock(EntityRepository::class), $this->paymentMethodRoute),
        );
    }

    #[Test]
    public function testThePaymentMethodOfTheHandlerIsReturnedWhenTheBuyerMayUseIt(): void
    {
        $context = $this->salesChannelContext();
        $this->paymentHandler->expects(static::once())->method('paymentMethodId')->with(self::SALES_CHANNEL_ID)->willReturn(self::PAYMENT_METHOD_ID);
        $this->paymentMethodAvailable(true);

        self::assertSame(self::PAYMENT_METHOD_ID, $this->resolver->resolve($this->instrument(self::HANDLER_ID), $context));
    }

    #[Test]
    public function testAHandlerThatIsNotRegisteredIsRefused(): void
    {
        $this->expectExceptionObject(CompletionPaymentException::handlerNotRegistered('com.example.unknown'));

        $this->resolver->resolve($this->instrument('com.example.unknown'), $this->salesChannelContext());
    }

    #[Test]
    public function testAHandlerThatDoesNotStandForAShopwarePaymentMethodCannotBeReached(): void
    {
        $handler = $this->createMock(PaymentHandlerInterface::class);
        $handler->method('supports')->willReturn(true);
        $resolver = new RegisteredHandlerPaymentMethodResolver([$handler], new SalesChannelPaymentMethods($this->createMock(EntityRepository::class), $this->paymentMethodRoute));

        $this->expectExceptionObject(CompletionPaymentException::handlerNotRegistered(self::HANDLER_ID));

        $resolver->resolve($this->instrument(self::HANDLER_ID), $this->salesChannelContext());
    }

    #[Test]
    public function testAnEntryPointWithoutInstrumentIsRefusedInsteadOfKeepingTheDefaultPaymentMethod(): void
    {
        $this->expectExceptionObject(CompletionPaymentException::handlerNotRegistered(null));

        $this->resolver->resolve(null, $this->salesChannelContext());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unusablePaymentMethodIdProvider(): iterable
    {
        yield 'no payment method in the channel' => [null];
        yield 'an empty string' => [''];
        yield 'a string that is no uuid' => ['invoice'];
    }

    #[DataProvider('unusablePaymentMethodIdProvider')]
    #[Test]
    public function testAPaymentMethodIdThatIsNoUuidIsRefusedWithoutCheckingItsAvailability(?string $paymentMethodId): void
    {
        $this->paymentHandler->method('paymentMethodId')->willReturn($paymentMethodId);
        $this->paymentMethodRoute->expects(static::never())->method('load');

        $this->expectExceptionObject(CompletionPaymentException::paymentMethodUnavailable(self::HANDLER_ID));

        $this->resolver->resolve($this->instrument(self::HANDLER_ID), $this->salesChannelContext());
    }

    #[Test]
    public function testAPaymentMethodThatIsNotAvailableToTheBuyerIsRefused(): void
    {
        $this->paymentHandler->method('paymentMethodId')->willReturn(self::PAYMENT_METHOD_ID);
        $this->paymentMethodAvailable(false);

        $this->expectExceptionObject(CompletionPaymentException::paymentMethodUnavailable(self::HANDLER_ID));

        $this->resolver->resolve($this->instrument(self::HANDLER_ID), $this->salesChannelContext());
    }

    private function instrument(string $handlerId): PaymentInstrument
    {
        return new PaymentInstrument('instrument-1', $handlerId, 'invoice');
    }

    private function salesChannelContext(): SalesChannelContext
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);

        return $context;
    }

    private function paymentMethodAvailable(bool $isAvailable): void
    {
        $this->paymentMethodRoute->method('load')->willReturnCallback(
            static function (Request $request, SalesChannelContext $context, Criteria $criteria) use ($isAvailable): PaymentMethodRouteResponse {
                $entities = new PaymentMethodCollection();
                if ($isAvailable) {
                    $paymentMethod = new PaymentMethodEntity();
                    $paymentMethod->setId(self::PAYMENT_METHOD_ID);
                    $entities->add($paymentMethod);
                }

                return new PaymentMethodRouteResponse(new EntitySearchResult('payment_method', $entities->count(), $entities, null, $criteria, Context::createDefaultContext()));
            },
        );
    }
}
