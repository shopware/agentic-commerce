<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Functional\Ucp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\CashPayment;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\InvoicePayment;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PrePayment;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drives the UCP checkout capability end to end through the booted kernel against a seeded
 * storefront product: create / get / update the session, complete it into a real Shopware order,
 * and read that order back via its persisted Shopware context token.
 *
 * The only checkout concern left to the deployed-stack smoke is the outbound, signed order webhook:
 * the smoke verifies it is actually delivered to an external endpoint with `signature`,
 * `signature-input`, and `content-digest` headers — on-the-wire delivery a booted kernel can't
 * observe. See {@see UcpFlowTestBehaviour} for the request-context setup.
 *
 * @internal
 */
final class UcpCheckoutFlowTest extends TestCase
{
    use UcpFlowTestBehaviour;

    private const INVOICE_HANDLER_ID = 'com.shopware.invoice';

    /** A postal address of `types/postal_address.json`. */
    private const SHIPPING_ADDRESS = ['street_address' => 'Kernel Street 1', 'address_locality' => 'Berlin', 'postal_code' => '12345', 'address_country' => 'DE'];

    #[Test]
    public function testCheckoutCreateUpdateCompleteAndOrderRead(): void
    {
        $this->configureUcpRuntime();
        $productId = $this->seedStorefrontProduct('Kernel Test Album');
        $lineItem = static fn (int $quantity): array => ['item' => ['id' => $productId], 'quantity' => $quantity];
        $buyer = ['email' => 'kernel-tester@example.com', 'first_name' => 'Kernel', 'last_name' => 'Tester'];

        $create = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions', ['line_items' => [$lineItem(1)], 'buyer' => $buyer, 'fulfillment' => $this->shipping()]);
        self::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());
        $checkout = $this->decode($create);
        $checkoutId = $checkout['id'];
        self::assertNotEmpty($checkoutId);

        $get = $this->ucpRequest('GET', '/ucp/v1/checkout-sessions/'.$checkoutId);
        self::assertSame(Response::HTTP_OK, $get->getStatusCode(), (string) $get->getContent());
        self::assertSame($checkoutId, $this->decode($get)['id']);

        // Update Checkout names the line items a fulfillment method covers (shopping/checkout.md).
        $lineItemIds = array_column($checkout['line_items'], 'id');
        $update = $this->ucpRequest('PUT', '/ucp/v1/checkout-sessions/'.$checkoutId, [
            'line_items' => [$lineItem(2)],
            'buyer' => $buyer,
            'fulfillment' => $this->shipping($lineItemIds),
        ]);
        self::assertSame(Response::HTTP_OK, $update->getStatusCode(), (string) $update->getContent());
        $updated = $this->decode($update);
        self::assertSame(2, $updated['line_items'][0]['quantity'], 'Expected checkout.update to change the line-item quantity.');
        self::assertSame('ready_for_complete', $updated['status'], 'Expected an addressed checkout with a buyer to be ready for completion.');

        $complete = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions/'.$checkoutId.'/complete', ['payment' => ['instruments' => [$this->invoiceInstrument()]]]);
        self::assertSame(Response::HTTP_OK, $complete->getStatusCode(), (string) $complete->getContent());
        $completed = $this->decode($complete);
        self::assertSame('completed', $completed['status'], 'Expected checkout.complete to complete the session.');
        $orderId = $completed['order']['id'] ?? null;
        self::assertNotEmpty($orderId, 'Expected checkout.complete to create a Shopware order.');

        $completeAgain = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions/'.$checkoutId.'/complete', ['payment' => ['instruments' => [$this->invoiceInstrument()]]]);
        self::assertSame(Response::HTTP_OK, $completeAgain->getStatusCode(), (string) $completeAgain->getContent());
        $replayed = $this->decode($completeAgain);
        self::assertSame('completed', $replayed['status'], 'Expected a second checkout.complete to replay the completed session.');
        self::assertSame($orderId, $replayed['order']['id'] ?? null, 'Expected a second checkout.complete to place no second order.');

        $completedGet = $this->ucpRequest('GET', '/ucp/v1/checkout-sessions/'.$checkoutId);
        self::assertSame(Response::HTTP_OK, $completedGet->getStatusCode(), (string) $completedGet->getContent());
        $read = $this->decode($completedGet);
        self::assertSame('completed', $read['status'], 'Expected checkout.get to keep the paid session completed.');
        self::assertSame($orderId, $read['order']['id'] ?? null);

        // An order is served to the platform that placed it, identified by its profile.
        $order = $this->ucpRequest('GET', '/ucp/v1/orders/'.$orderId);
        self::assertSame(Response::HTTP_OK, $order->getStatusCode(), (string) $order->getContent());
        self::assertSame($orderId, $this->decode($order)['id'], 'Expected the order read to return the created order.');

        static::getContainer()->get(StateMachineRegistry::class)->transition(
            new Transition('order', $orderId, StateMachineTransitionActions::ACTION_CANCEL, 'stateId'),
            Context::createDefaultContext(),
        );

        $cancelledOrder = $this->ucpRequest('GET', '/ucp/v1/orders/'.$orderId);
        self::assertSame(Response::HTTP_OK, $cancelledOrder->getStatusCode(), (string) $cancelledOrder->getContent());
        self::assertSame('cancellation', $this->decode($cancelledOrder)['adjustments'][0]['type'] ?? null, 'Expected order.read to reflect the merchant cancellation.');
    }

    #[Test]
    public function testCompletingWithTheInvoiceHandlerPlacesTheOrderWithTheInvoiceMethodWhileTheChannelDefaultIsAnother(): void
    {
        $this->configureUcpRuntime();
        $paymentMethodIdByHandlerClass = $this->offerPaymentMethods(CashPayment::class, InvoicePayment::class);
        $this->refreshMerchantProfile();

        $completedCheckout = $this->completeCheckoutWith('Invoice Album', 'UCP-IT-INVOICE', self::INVOICE_HANDLER_ID);

        self::assertSame('completed', $completedCheckout['status']);
        self::assertSame(
            [$paymentMethodIdByHandlerClass[InvoicePayment::class]],
            $this->orderPaymentMethodIds($completedCheckout['order']['id']),
            'Expected the order to carry the payment method of the handler the agent named, not the channel default.',
        );
        self::assertNotSame($paymentMethodIdByHandlerClass[CashPayment::class], $paymentMethodIdByHandlerClass[InvoicePayment::class]);
    }

    #[Test]
    public function testAHandlerWhoseMethodTheSalesChannelDoesNotOfferIsAbsentFromTheProfileAndRefused(): void
    {
        $this->configureUcpRuntime();
        $this->offerPaymentMethods(CashPayment::class, InvoicePayment::class);
        $this->refreshMerchantProfile();
        $this->offerPaymentMethods(CashPayment::class);

        $profileResponse = $this->ucpRequest('GET', '/.well-known/ucp');
        self::assertSame(Response::HTTP_OK, $profileResponse->getStatusCode(), (string) $profileResponse->getContent());
        // `payment_handlers` maps a handler name to a list of handler instances, each with its `id`.
        $advertisedHandlers = $this->decode($profileResponse)['ucp']['payment_handlers'] ?? [];
        $advertisedHandlerIds = array_column(array_merge(...array_values($advertisedHandlers)), 'id');
        self::assertNotContains(self::INVOICE_HANDLER_ID, $advertisedHandlerIds);
        self::assertContains('com.shopware.cash_on_delivery', $advertisedHandlerIds);

        $this->assertCompletionIsRefusedWithoutPlacingAnOrder(['instruments' => [$this->invoiceInstrument()]], false);
    }

    #[Test]
    public function testCompletionWithoutAnInstrumentIsRefusedWithoutPlacingAnOrder(): void
    {
        $this->assertCompletionIsRefusedWithoutPlacingAnOrder([]);
    }

    #[Test]
    public function testCompletionWithAHandlerTheProfileDoesNotAdvertiseIsRefusedWithoutPlacingAnOrder(): void
    {
        $this->assertCompletionIsRefusedWithoutPlacingAnOrder(['instruments' => [['id' => 'instrument-1', 'type' => 'invoice', 'handler_id' => 'com.example.deactivated']]]);
    }

    /**
     * Called by two tests rather than fed by a data provider, because the 6.5 lanes run this suite
     * on PHPUnit 9, which ignores the `DataProvider` attribute.
     *
     * @param array<string, mixed> $payment
     */
    private function assertCompletionIsRefusedWithoutPlacingAnOrder(array $payment, bool $configuresRuntime = true): void
    {
        if ($configuresRuntime) {
            $this->configureUcpRuntime();
        }

        $productId = $this->seedStorefrontProduct('Refused Album', 'UCP-IT-REFUSED');
        $buyerEmail = 'refused-completion@example.com';

        $create = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions', [
            'line_items' => [['item' => ['id' => $productId], 'quantity' => 1]],
            'buyer' => ['email' => $buyerEmail, 'first_name' => 'Refused', 'last_name' => 'Completion'],
            'fulfillment' => $this->shipping(),
        ]);
        self::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());
        $checkoutId = $this->decode($create)['id'];

        $statusBeforeCompletion = $this->decode($this->ucpRequest('GET', '/ucp/v1/checkout-sessions/'.$checkoutId))['status'];

        $complete = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions/'.$checkoutId.'/complete', ['payment' => $payment]);

        self::assertSame(Response::HTTP_OK, $complete->getStatusCode(), (string) $complete->getContent());
        $refused = $this->decode($complete);
        self::assertSame($statusBeforeCompletion, $refused['status'], 'A refusal keeps the status the checkout had');
        self::assertArrayNotHasKey('order', $refused);
        $paymentFailedMessages = array_values(array_filter($refused['messages'] ?? [], static fn (array $message): bool => 'payment_failed' === ($message['code'] ?? null)));
        self::assertCount(1, $paymentFailedMessages);
        self::assertSame('error', $paymentFailedMessages[0]['type']);
        self::assertSame('recoverable', $paymentFailedMessages[0]['severity']);

        $connection = static::getContainer()->get(Connection::class);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM order_customer WHERE email = :email', ['email' => $buyerEmail]), 'Expected the refused completion to place no order.');
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM customer WHERE email = :email', ['email' => $buyerEmail]), 'Expected the refused completion to register no guest customer.');
    }

    #[Test]
    public function testCheckoutCarriesTheSalesChannelLegalPagesAsLinks(): void
    {
        $this->configureUcpRuntime();
        $productId = $this->seedStorefrontProduct('Legal Links Album', 'UCP-IT-LEGAL');
        $lineItem = static fn (int $quantity): array => ['item' => ['id' => $productId], 'quantity' => $quantity];
        $buyer = ['email' => 'legal-links@example.com', 'first_name' => 'Legal', 'last_name' => 'Links'];

        $tosPage = $this->createCmsPage('UCP terms of service');
        $privacyPage = $this->createCmsPage('UCP privacy policy');
        $refundPage = $this->createCmsPage('UCP refund policy');
        $otherChannelShippingPage = $this->createCmsPage('Other channel shipping policy');

        $otherSalesChannelId = TestDefaults::SALES_CHANNEL;
        self::assertNotSame($this->ucpSalesChannelId, $otherSalesChannelId);

        $config = static::getContainer()->get(SystemConfigService::class);
        $config->set('core.basicInformation.tosPage', $tosPage, $this->ucpSalesChannelId);
        $config->set('core.basicInformation.privacyPage', $privacyPage, $this->ucpSalesChannelId);
        $config->set('core.basicInformation.revocationPage', $refundPage, $this->ucpSalesChannelId);
        $config->set('core.basicInformation.shippingPaymentInfoPage', null, $this->ucpSalesChannelId);
        $config->set('core.basicInformation.shippingPaymentInfoPage', null);
        $config->set('core.basicInformation.shippingPaymentInfoPage', $otherChannelShippingPage, $otherSalesChannelId);

        $cmsPath = null !== static::getContainer()->get('router')->getRouteCollection()->get('frontend.cms.page.full')
            ? '/page/cms/'
            : '/widgets/cms/';
        $expectedLegalLinks = [
            ['type' => 'terms_of_service', 'url' => $this->ucpDomain.$cmsPath.$tosPage],
            ['type' => 'privacy_policy', 'url' => $this->ucpDomain.$cmsPath.$privacyPage],
            ['type' => 'refund_policy', 'url' => $this->ucpDomain.$cmsPath.$refundPage],
        ];

        $create = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions', ['line_items' => [$lineItem(1)], 'buyer' => $buyer, 'fulfillment' => $this->shipping()]);
        self::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());
        $checkout = $this->decode($create);
        $checkoutId = $checkout['id'];
        $this->assertLegalLinks($expectedLegalLinks, $checkout);

        $get = $this->ucpRequest('GET', '/ucp/v1/checkout-sessions/'.$checkoutId);
        self::assertSame(Response::HTTP_OK, $get->getStatusCode(), (string) $get->getContent());
        $this->assertLegalLinks($expectedLegalLinks, $this->decode($get));

        $update = $this->ucpRequest('PUT', '/ucp/v1/checkout-sessions/'.$checkoutId, [
            'line_items' => [$lineItem(2)],
            'buyer' => $buyer,
            'fulfillment' => $this->shipping(array_column($checkout['line_items'], 'id')),
        ]);
        self::assertSame(Response::HTTP_OK, $update->getStatusCode(), (string) $update->getContent());
        $this->assertLegalLinks($expectedLegalLinks, $this->decode($update));

        $complete = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions/'.$checkoutId.'/complete', ['payment' => ['instruments' => [$this->invoiceInstrument()]]]);
        self::assertSame(Response::HTTP_OK, $complete->getStatusCode(), (string) $complete->getContent());
        $completed = $this->decode($complete);
        self::assertSame('completed', $completed['status']);
        $this->assertLegalLinks($expectedLegalLinks, $completed);

        $completedGet = $this->ucpRequest('GET', '/ucp/v1/checkout-sessions/'.$checkoutId);
        self::assertSame(Response::HTTP_OK, $completedGet->getStatusCode(), (string) $completedGet->getContent());
        $this->assertLegalLinks($expectedLegalLinks, $this->decode($completedGet));
    }

    /**
     * `links` carries the legal links only; the handoff URL is the separate `continue_url`
     * (`schemas/shopping/checkout.json`).
     *
     * @param list<array<string, string>> $expectedLegalLinks
     * @param array<string, mixed>        $checkout
     */
    private function assertLegalLinks(array $expectedLegalLinks, array $checkout): void
    {
        $links = $checkout['links'] ?? [];
        self::assertIsArray($links);
        self::assertSame($expectedLegalLinks, $links);

        foreach ($links as $link) {
            self::assertStringStartsWith($this->ucpDomain.'/', $link['url']);
        }
        self::assertNotContains('shipping_policy', array_column($links, 'type'), 'Another sales channel\'s shipping page must not leak into this one.');
    }

    /**
     * @param list<string> $lineItemIds the checkout line items the method covers; a create needs none
     *
     * @return array<string, mixed>
     */
    private function shipping(array $lineItemIds = []): array
    {
        $method = ['type' => 'shipping'];
        if ([] !== $lineItemIds) {
            $method['line_item_ids'] = $lineItemIds;
        }

        return ['methods' => [$method + ['destinations' => [self::SHIPPING_ADDRESS]]]];
    }

    /**
     * @return array<string, string>
     */
    private function invoiceInstrument(): array
    {
        return ['id' => 'instrument-1', 'type' => 'invoice', 'handler_id' => self::INVOICE_HANDLER_ID];
    }

    /**
     * @return array<string, mixed>
     */
    private function completeCheckoutWith(string $productName, string $productNumber, string $handlerId): array
    {
        $productId = $this->seedStorefrontProduct($productName, $productNumber);

        $createResponse = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions', [
            'line_items' => [['item' => ['id' => $productId], 'quantity' => 1]],
            'buyer' => ['email' => 'handler-mapping@example.com', 'first_name' => 'Handler', 'last_name' => 'Mapping'],
            'fulfillment' => $this->shipping(),
        ]);
        self::assertSame(Response::HTTP_CREATED, $createResponse->getStatusCode(), (string) $createResponse->getContent());
        $checkoutId = $this->decode($createResponse)['id'];

        $completionResponse = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions/'.$checkoutId.'/complete', ['payment' => ['instruments' => [['id' => 'instrument-1', 'type' => 'invoice', 'handler_id' => $handlerId]]]]);
        self::assertSame(Response::HTTP_OK, $completionResponse->getStatusCode(), (string) $completionResponse->getContent());

        return $this->decode($completionResponse);
    }

    /**
     * @param class-string $defaultHandlerClass
     * @param class-string ...$offeredHandlerClasses
     *
     * @return array<class-string, string>
     */
    private function offerPaymentMethods(string $defaultHandlerClass, string ...$offeredHandlerClasses): array
    {
        $paymentMethodRepository = static::getContainer()->get('payment_method.repository');
        $paymentMethodIdByHandlerClass = [];
        foreach ([InvoicePayment::class, PrePayment::class, CashPayment::class] as $handlerClass) {
            $paymentMethodId = $paymentMethodRepository->searchIds((new Criteria())->addFilter(new EqualsFilter('handlerIdentifier', $handlerClass))->setLimit(1), Context::createDefaultContext())->firstId();
            self::assertIsString($paymentMethodId, \sprintf('Expected the test database to hold a payment method for %s.', $handlerClass));
            $paymentMethodIdByHandlerClass[$handlerClass] = $paymentMethodId;
        }
        $paymentMethodRepository->update(array_map(static fn (string $id): array => ['id' => $id, 'active' => true], array_values($paymentMethodIdByHandlerClass)), Context::createDefaultContext());

        static::getContainer()->get(Connection::class)->executeStatement(
            'DELETE FROM sales_channel_payment_method WHERE sales_channel_id = :salesChannelId',
            ['salesChannelId' => Uuid::fromHexToBytes($this->ucpSalesChannelId)],
        );
        static::getContainer()->get('sales_channel.repository')->update([[
            'id' => $this->ucpSalesChannelId,
            'paymentMethodId' => $paymentMethodIdByHandlerClass[$defaultHandlerClass],
            'paymentMethods' => array_map(
                static fn (string $handlerClass): array => ['id' => $paymentMethodIdByHandlerClass[$handlerClass]],
                [$defaultHandlerClass, ...$offeredHandlerClasses],
            ),
        ]], Context::createDefaultContext());

        return $paymentMethodIdByHandlerClass;
    }

    /**
     * @return list<string>
     */
    private function orderPaymentMethodIds(string $orderId): array
    {
        /** @var list<string> $orderPaymentMethodIds */
        $orderPaymentMethodIds = static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT LOWER(HEX(payment_method_id)) FROM order_transaction WHERE order_id = :orderId',
            ['orderId' => Uuid::fromHexToBytes($orderId)],
        );

        return $orderPaymentMethodIds;
    }

    private function createCmsPage(string $name): string
    {
        $id = Uuid::randomHex();
        static::getContainer()->get('cms_page.repository')->create([
            ['id' => $id, 'type' => 'page', 'name' => $name],
        ], Context::createDefaultContext());

        return $id;
    }
}
