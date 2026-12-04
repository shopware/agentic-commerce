<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\InvoicePayment;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Swag\AgenticCommerce\Ucp\Payment\SalesChannelPaymentMethods;
use Swag\AgenticCommerce\Ucp\Payment\ShopwareOfflinePaymentHandler;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;

/** @internal */
#[CoversClass(ShopwareOfflinePaymentHandler::class)]
final class ShopwareOfflinePaymentHandlerTest extends TestCase
{
    use BuildsUcpRequestContext;

    private const SALES_CHANNEL_ID = '00000000000000000000000000000001';
    private const PAYMENT_METHOD_ID = '00000000000000000000000000000002';

    /** @var EntityRepository<\Shopware\Core\Checkout\Payment\PaymentMethodCollection>&MockObject */
    private EntityRepository&MockObject $paymentMethodRepository;

    private ShopwareOfflinePaymentHandler $handler;

    protected function setUp(): void
    {
        $this->paymentMethodRepository = $this->createMock(EntityRepository::class);
        $this->handler = new ShopwareOfflinePaymentHandler(
            ShopwareOfflinePaymentHandler::INVOICE_ID,
            InvoicePayment::class,
            new SalesChannelPaymentMethods($this->paymentMethodRepository, $this->createMock(AbstractPaymentMethodRoute::class)),
        );
    }

    #[Test]
    public function testItIsPublishedUnderItsIdWithTheInstrumentTypeItAccepts(): void
    {
        $this->channelOffersTheMethod(true);

        $descriptor = $this->handler->descriptor(self::ucpRequestContext(self::SALES_CHANNEL_ID));

        self::assertNotNull($descriptor);
        self::assertSame('com.shopware.invoice', $descriptor->name);
        self::assertSame('com.shopware.invoice', $descriptor->id);
        self::assertSame('2026-08-25', $descriptor->version);
        self::assertSame('https://developer.shopware.com/ucp/payment-handlers/invoice', $descriptor->spec);
        self::assertSame([['type' => 'invoice']], $descriptor->availableInstruments);
        self::assertFalse($descriptor->config['tokenization']);
        self::assertSame(['id' => 'com.shopware.invoice', 'version' => '2026-08-25', 'spec' => 'https://developer.shopware.com/ucp/payment-handlers/invoice', 'config' => $descriptor->config, 'available_instruments' => [['type' => 'invoice']]], $descriptor->toWire());
    }

    #[Test]
    public function testTheInstrumentTypeOfAMultiWordHandlerKeepsItsUnderscoresAndItsSpecUrlUsesDashes(): void
    {
        $this->channelOffersTheMethod(true);
        $handler = new ShopwareOfflinePaymentHandler(ShopwareOfflinePaymentHandler::CASH_ON_DELIVERY_ID, InvoicePayment::class, new SalesChannelPaymentMethods($this->paymentMethodRepository, $this->createMock(AbstractPaymentMethodRoute::class)));

        $descriptor = $handler->descriptor(self::ucpRequestContext(self::SALES_CHANNEL_ID));

        self::assertSame([['type' => 'cash_on_delivery']], $descriptor?->availableInstruments);
        self::assertSame('https://developer.shopware.com/ucp/payment-handlers/cash-on-delivery', $descriptor->spec);
    }

    #[Test]
    public function testItIsNotPublishedOnAChannelThatDoesNotOfferItsPaymentMethod(): void
    {
        $this->channelOffersTheMethod(false);

        self::assertNull($this->handler->descriptor(self::ucpRequestContext(self::SALES_CHANNEL_ID)));
    }

    #[Test]
    public function testItIsNotPublishedWithoutATenant(): void
    {
        $this->paymentMethodRepository->expects(static::never())->method('searchIds');

        self::assertNull($this->handler->descriptor(self::ucpRequestContext(null)));
    }

    #[Test]
    public function testItAcceptsOnlyAnInstrumentNamingItsId(): void
    {
        self::assertTrue($this->handler->supports(new PaymentInstrument('instrument-1', 'com.shopware.invoice', 'invoice')));
        self::assertFalse($this->handler->supports(new PaymentInstrument('instrument-1', 'com.shopware.prepayment', 'invoice')));
    }

    #[Test]
    public function testItResolvesTheFirstActivePaymentMethodOfTheChannelThatRunsItsHandlerClass(): void
    {
        $this->channelOffersTheMethod(true);

        self::assertSame(self::PAYMENT_METHOD_ID, $this->handler->paymentMethodId(self::SALES_CHANNEL_ID));
    }

    #[Test]
    public function testItHasNoPaymentMethodWhereTheChannelOffersNone(): void
    {
        $this->channelOffersTheMethod(false);

        self::assertNull($this->handler->paymentMethodId(self::SALES_CHANNEL_ID));
    }

    #[Test]
    public function testItNamesTheCoreHandlerClassAndItsId(): void
    {
        self::assertSame(InvoicePayment::class, $this->handler->coreHandlerClass());
        self::assertSame('com.shopware.invoice', $this->handler->id());
    }

    #[Test]
    public function testItIsPaidThroughTheOrderAndNeverThroughProcess(): void
    {
        $this->expectException(\LogicException::class);

        $this->handler->process(
            new Checkout('checkout-1', CheckoutStatus::ReadyForComplete, 'EUR', [], [], []),
            new PaymentInstrument('instrument-1', 'com.shopware.invoice', 'invoice'),
            self::ucpRequestContext(self::SALES_CHANNEL_ID),
        );
    }

    private function channelOffersTheMethod(bool $offered): void
    {
        $this->paymentMethodRepository->method('searchIds')->willReturnCallback(
            static fn (Criteria $criteria, Context $context): IdSearchResult => new IdSearchResult(
                $offered ? 1 : 0,
                $offered ? [self::PAYMENT_METHOD_ID => ['primaryKey' => self::PAYMENT_METHOD_ID, 'data' => []]] : [],
                $criteria,
                $context,
            ),
        );
    }
}
