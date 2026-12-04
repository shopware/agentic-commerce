<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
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
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentException;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\RegisteredHandlerCompletionPayment;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\RegisteredHandlerPaymentMethodResolver;
use Swag\AgenticCommerce\Ucp\Payment\SalesChannelPaymentMethods;
use Swag\AgenticCommerce\Ucp\Payment\ShopwarePaymentHandlerInterface;
use Symfony\Component\HttpFoundation\Request;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;

/** @internal */
#[CoversClass(RegisteredHandlerCompletionPayment::class)]
final class RegisteredHandlerCompletionPaymentTest extends TestCase
{
    use BuildsUcpRequestContext;

    private const HANDLER_ID = 'com.shopware.invoice';
    private const PAYMENT_METHOD_ID = '00000000000000000000000000000001';
    private const SALES_CHANNEL_ID = '00000000000000000000000000000002';
    private const LANGUAGE_ID = '00000000000000000000000000000003';
    private const CURRENCY_ID = '00000000000000000000000000000004';
    private const DOMAIN_ID = '00000000000000000000000000000005';
    private const CUSTOMER_ID = '00000000000000000000000000000006';
    private const CONTEXT_TOKEN = 'context-token';

    private ShopwarePaymentHandlerInterface&MockObject $handler;

    private AbstractPaymentMethodRoute&MockObject $paymentMethodRoute;

    private AbstractContextSwitchRoute&MockObject $contextSwitchRoute;

    private SalesChannelContextServiceInterface&MockObject $contextService;

    private RegisteredHandlerCompletionPayment $applier;

    protected function setUp(): void
    {
        $this->handler = $this->createMock(ShopwarePaymentHandlerInterface::class);
        $this->handler->method('supports')->willReturnCallback(static fn (PaymentInstrument $instrument): bool => self::HANDLER_ID === $instrument->handlerId);
        $this->paymentMethodRoute = $this->createMock(AbstractPaymentMethodRoute::class);
        $this->contextSwitchRoute = $this->createMock(AbstractContextSwitchRoute::class);
        $this->contextService = $this->createMock(SalesChannelContextServiceInterface::class);
        $this->applier = new RegisteredHandlerCompletionPayment(
            new RegisteredHandlerPaymentMethodResolver(
                [$this->handler],
                new SalesChannelPaymentMethods($this->createMock(EntityRepository::class), $this->paymentMethodRoute),
            ),
            $this->contextSwitchRoute,
            $this->contextService,
        );
    }

    #[Test]
    public function testThePaymentMethodOfTheHandlerIsSwitchedToAndTheSwitchedContextReturned(): void
    {
        $instrument = new PaymentInstrument('instrument-1', self::HANDLER_ID, 'invoice');
        $context = $this->salesChannelContext();
        $requestContext = self::ucpRequestContext();
        $switchedContext = $this->createMock(SalesChannelContext::class);
        $this->handler->expects(static::once())->method('paymentMethodId')->with(self::SALES_CHANNEL_ID)->willReturn(self::PAYMENT_METHOD_ID);
        $this->paymentMethodAvailable(true);
        $this->contextSwitchRoute->expects(static::once())
            ->method('switchContext')
            ->willReturnCallback(static function (RequestDataBag $data, SalesChannelContext $switchedFrom) use ($context): ContextTokenResponse {
                self::assertSame(['paymentMethodId' => self::PAYMENT_METHOD_ID], $data->all());
                self::assertSame($context, $switchedFrom);

                return new ContextTokenResponse(self::CONTEXT_TOKEN);
            });
        $this->contextService->expects(static::once())
            ->method('get')
            ->willReturnCallback(static function (SalesChannelContextServiceParameters $parameters) use ($switchedContext): SalesChannelContext {
                self::assertSame(self::SALES_CHANNEL_ID, $parameters->getSalesChannelId());
                self::assertSame(self::CONTEXT_TOKEN, $parameters->getToken());
                self::assertSame(self::LANGUAGE_ID, $parameters->getLanguageId());
                self::assertSame(self::CURRENCY_ID, $parameters->getCurrencyId());
                self::assertSame(self::DOMAIN_ID, $parameters->getDomainId());
                self::assertSame(self::CUSTOMER_ID, $parameters->getCustomerId());

                return $switchedContext;
            });

        self::assertSame($switchedContext, $this->applier->apply($instrument, $context, $requestContext));
    }

    #[Test]
    public function testAnInstrumentTheResolverRefusesSwitchesNothing(): void
    {
        $this->contextSwitchRoute->expects(static::never())->method('switchContext');

        $this->expectExceptionObject(CompletionPaymentException::handlerNotRegistered('com.example.unknown'));

        $this->applier->apply(new PaymentInstrument('instrument-1', 'com.example.unknown', 'invoice'), $this->salesChannelContext(), self::ucpRequestContext());
    }

    #[Test]
    public function testItIsTheEndOfTheDecorationChain(): void
    {
        $this->expectException(DecorationPatternException::class);

        $this->applier->getDecorated();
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

    private function salesChannelContext(): SalesChannelContext&MockObject
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn(self::SALES_CHANNEL_ID);
        $context->method('getToken')->willReturn(self::CONTEXT_TOKEN);
        $context->method('getLanguageId')->willReturn(self::LANGUAGE_ID);
        $context->method('getCurrencyId')->willReturn(self::CURRENCY_ID);
        $context->method('getDomainId')->willReturn(self::DOMAIN_ID);
        $context->method('getCustomerId')->willReturn(self::CUSTOMER_ID);

        return $context;
    }
}
