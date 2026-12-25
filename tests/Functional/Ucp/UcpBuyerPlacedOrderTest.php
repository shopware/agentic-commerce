<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Functional\Ucp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Framework\Test\TestCaseBase\EventDispatcherBehaviour;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Payment\ShopwareOfflinePaymentHandler;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drives the buyer side of the checkout handoff through the booted kernel: the agent creates a
 * checkout session, the buyer adopts its context token over the Store API, registers as a guest
 * (which rotates the token) and places the order — the way a storefront behind `continue_url`
 * does. The checkout must then read `completed` without `checkout.complete` ever being called.
 *
 * @internal
 */
final class UcpBuyerPlacedOrderTest extends TestCase
{
    use EventDispatcherBehaviour;
    use UcpFlowTestBehaviour;

    #[Test]
    public function testABuyerPlacedOrderCompletesTheCheckout(): void
    {
        $this->configureUcpRuntime();
        $productId = $this->seedStorefrontProduct('Buyer Placed Album', 'UCP-IT-BUYER');

        $create = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions', [
            'line_items' => [['item' => ['id' => $productId, 'title' => 'Buyer Placed Album', 'price' => 19.99], 'quantity' => 1]],
            'buyer' => ['email' => 'agent-buyer@example.com', 'first_name' => 'Agent', 'last_name' => 'Buyer'],
            'fulfillment' => ['type' => 'shipping', 'extra' => ['shipping_address' => ['street' => 'Kernel Street 1', 'zipcode' => '12345', 'city' => 'Berlin', 'country_code' => 'DE']]],
        ]);
        self::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());
        $checkoutId = $this->decode($create)['id'];
        self::assertNotEmpty($checkoutId);

        $buyerToken = $this->registerGuest($checkoutId);
        self::assertNotSame($checkoutId, $buyerToken, 'Guest registration must rotate the context token.');

        $order = $this->storeApiRequest('POST', '/store-api/checkout/order', [], $buyerToken);
        self::assertSame(Response::HTTP_OK, $order->getStatusCode(), (string) $order->getContent());
        $orderId = $this->decode($order)['id'];
        self::assertNotEmpty($orderId);

        self::assertSame(1, $this->completionRows($checkoutId), 'Expected the buyer-placed order to write the completion record.');
        self::assertSame('handoff', $this->completionPath($checkoutId), 'Expected the buyer-placed order to record the handoff path.');

        $get = $this->ucpRequest('GET', '/ucp/v1/checkout-sessions/'.$checkoutId);
        self::assertSame(Response::HTTP_OK, $get->getStatusCode(), (string) $get->getContent());
        $checkout = $this->decode($get);
        self::assertSame('completed', $checkout['status'], 'Expected checkout.get to report the buyer-placed order as completed.');
        self::assertSame($orderId, $checkout['order']['id'] ?? null, 'Expected the completed checkout to carry the buyer\'s order.');
        self::assertNotEmpty($checkout['line_items'], 'Expected the completed checkout to carry the order line items.');

        $orderRead = $this->ucpRequest('GET', '/ucp/v1/orders/'.$orderId, null, [
            'HTTP_SW_CONTEXT_TOKEN' => $this->completedCheckoutContextToken($checkoutId),
        ]);
        self::assertSame(Response::HTTP_OK, $orderRead->getStatusCode(), (string) $orderRead->getContent());
        self::assertSame($orderId, $this->decode($orderRead)['id'], 'Expected the secured order read to return the buyer\'s order.');
    }

    #[Test]
    public function testAnAgentCannotPayAnOrderTheBuyerIsStillPayingAtAPaymentProvider(): void
    {
        $this->configureUcpRuntime();
        $productId = $this->seedStorefrontProduct('Provider Paid Album', 'UCP-IT-PROVIDER');
        $lineItems = [['item' => ['id' => $productId, 'title' => 'Provider Paid Album', 'price' => 19.99], 'quantity' => 1]];

        $create = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions', [
            'line_items' => $lineItems,
            'buyer' => ['email' => 'agent-buyer@example.com', 'first_name' => 'Agent', 'last_name' => 'Buyer'],
            'fulfillment' => ['type' => 'shipping', 'extra' => ['shipping_address' => ['street' => 'Kernel Street 1', 'zipcode' => '12345', 'city' => 'Berlin', 'country_code' => 'DE']]],
        ]);
        self::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());
        $checkoutId = $this->decode($create)['id'];
        $buyerToken = $this->registerGuest($checkoutId);

        $this->addEventListener(
            static::getContainer()->get('event_dispatcher'),
            CheckoutOrderPlacedEvent::class,
            static function (CheckoutOrderPlacedEvent $event): void {
                foreach ($event->getOrder()->getTransactions() ?? [] as $transaction) {
                    $transaction->getPaymentMethod()?->setHandlerIdentifier('Swag\\PayPal\\Checkout\\Payment\\Handler\\PayPalPaymentHandler');
                }
            },
            1000,
        );
        $order = $this->storeApiRequest('POST', '/store-api/checkout/order', [], $buyerToken);
        self::assertSame(Response::HTTP_OK, $order->getStatusCode(), (string) $order->getContent());
        $orderId = $this->decode($order)['id'];

        $get = $this->ucpRequest('GET', '/ucp/v1/checkout-sessions/'.$checkoutId);
        self::assertSame(Response::HTTP_OK, $get->getStatusCode(), (string) $get->getContent());
        self::assertSame('complete_in_progress', $this->decode($get)['status']);

        $complete = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions/'.$checkoutId.'/complete', [
            'id' => $checkoutId,
            'payment' => ['instruments' => [['id' => 'instrument-1', 'type' => 'invoice', 'handler_id' => ShopwareOfflinePaymentHandler::INVOICE_ID]]],
        ]);
        self::assertSame(Response::HTTP_OK, $complete->getStatusCode(), (string) $complete->getContent());
        self::assertSame('complete_in_progress', $this->decode($complete)['status']);

        $update = $this->ucpRequest('PATCH', '/ucp/v1/checkout-sessions/'.$checkoutId, [
            'id' => $checkoutId,
            'line_items' => $lineItems,
            'payment' => ['instruments' => [['id' => 'instrument-1', 'type' => 'invoice', 'handler_id' => ShopwareOfflinePaymentHandler::INVOICE_ID]]],
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $update->getStatusCode(), (string) $update->getContent());
        self::assertSame(
            'The buyer is still paying the order. The checkout can be updated once that payment fails.',
            $this->decode($update)['messages'][0]['content'] ?? null,
        );

        self::assertSame(['open'], static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT state.technical_name FROM order_transaction
             INNER JOIN state_machine_state state ON state.id = order_transaction.state_id
             WHERE order_transaction.order_id = UNHEX(:orderId)',
            ['orderId' => $orderId],
        ), 'Expected the transaction of the buyer\'s payment to stay the only one, and open.');
    }

    #[Test]
    public function testTheWebhookOfABuyerPlacedOrderWaitsInTheMessageQueue(): void
    {
        $this->configureUcpRuntime();
        static::getContainer()->get(UcpConfigService::class)->saveConfig(
            ['webhookUrlOverride' => 'https://'.parse_url($this->ucpDomain, \PHP_URL_HOST).'/agent-webhook'],
            $this->ucpSalesChannelId,
        );
        $productId = $this->seedStorefrontProduct('Queued Webhook Album', 'UCP-IT-QUEUED');

        $create = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions', [
            'line_items' => [['item' => ['id' => $productId, 'title' => 'Queued Webhook Album', 'price' => 19.99], 'quantity' => 1]],
            'buyer' => ['email' => 'agent-buyer@example.com', 'first_name' => 'Agent', 'last_name' => 'Buyer'],
            'fulfillment' => ['type' => 'shipping', 'extra' => ['shipping_address' => ['street' => 'Kernel Street 1', 'zipcode' => '12345', 'city' => 'Berlin', 'country_code' => 'DE']]],
        ]);
        self::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());

        $order = $this->storeApiRequest('POST', '/store-api/checkout/order', [], $this->registerGuest($this->decode($create)['id']));
        self::assertSame(Response::HTTP_OK, $order->getStatusCode(), (string) $order->getContent());

        $queuedWebhooks = static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT body FROM messenger_messages WHERE body LIKE :orderId AND CONCAT(body, headers) LIKE :message',
            ['orderId' => '%'.$this->decode($order)['id'].'%', 'message' => '%OrderWebhookMessage%'],
        );
        self::assertCount(1, $queuedWebhooks, 'Expected the order request to queue one webhook instead of sending it.');
        self::assertStringContainsString('order.created', $queuedWebhooks[0]);
    }

    #[Test]
    public function testAnAgentDrivenCompletionRecordsItsOwnOrder(): void
    {
        $this->configureUcpRuntime();
        $invoiceHandlerId = ShopwareOfflinePaymentHandler::INVOICE_ID;
        $productId = $this->seedStorefrontProduct('Agent Completed Album', 'UCP-IT-AGENT');

        $create = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions', [
            'line_items' => [['item' => ['id' => $productId, 'title' => 'Agent Completed Album', 'price' => 19.99], 'quantity' => 1]],
            'buyer' => ['email' => 'agent-completion@example.com', 'first_name' => 'Agent', 'last_name' => 'Completion'],
            'fulfillment' => ['type' => 'shipping', 'extra' => ['shipping_address' => ['street' => 'Kernel Street 1', 'zipcode' => '12345', 'city' => 'Berlin', 'country_code' => 'DE']]],
        ]);
        self::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());
        $checkoutId = $this->decode($create)['id'];

        $complete = $this->ucpRequest('POST', '/ucp/v1/checkout-sessions/'.$checkoutId.'/complete', [
            'id' => $checkoutId,
            'payment' => ['instruments' => [['id' => 'instrument-1', 'type' => 'invoice', 'handler_id' => $invoiceHandlerId]]],
        ]);
        self::assertSame(Response::HTTP_OK, $complete->getStatusCode(), (string) $complete->getContent());
        $completed = $this->decode($complete);
        self::assertSame('completed', $completed['status']);

        self::assertSame(1, $this->completionRows($checkoutId));
        // The record must carry the completer's own order: the checkout id is the record's
        // primary key, so a count alone cannot tell who wrote it.
        $storedOrderId = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(order_id)) FROM swag_agentic_commerce_ucp_checkout_completion WHERE checkout_id = :checkoutId',
            ['checkoutId' => $checkoutId],
        );
        self::assertSame($completed['order']['id'] ?? null, $storedOrderId, 'Expected the completion record to carry the agent-completed order.');
    }

    /**
     * Registers a guest on the checkout's context token, as the storefront does after
     * `continue_url`, and returns the rotated token.
     */
    private function registerGuest(string $contextToken): string
    {
        $connection = static::getContainer()->get(Connection::class);
        $salutationId = $connection->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        $countryId = $connection->fetchOne(
            'SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = UNHEX(:id)',
            ['id' => $this->ucpSalesChannelId],
        );

        $register = $this->storeApiRequest('POST', '/store-api/account/register', [
            'guest' => true,
            'salutationId' => $salutationId,
            'firstName' => 'Store',
            'lastName' => 'Buyer',
            'email' => 'buyer-placed-order@example.com',
            'acceptedDataProtection' => true,
            'storefrontUrl' => $this->ucpDomain,
            'billingAddress' => ['street' => 'Buyer Street 1', 'zipcode' => '12345', 'city' => 'Berlin', 'countryId' => $countryId],
        ], $contextToken);
        self::assertSame(Response::HTTP_OK, $register->getStatusCode(), (string) $register->getContent());

        $rotatedToken = $register->headers->get('sw-context-token');
        self::assertIsString($rotatedToken);

        return $rotatedToken;
    }

    /**
     * @param array<string, mixed>|null $json
     */
    private function storeApiRequest(string $method, string $path, ?array $json, string $contextToken): Response
    {
        $accessKey = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT access_key FROM sales_channel WHERE id = UNHEX(:id)',
            ['id' => $this->ucpSalesChannelId],
        );
        self::assertIsString($accessKey);

        $server = [
            'HTTP_SW_ACCESS_KEY' => $accessKey,
            'HTTP_SW_CONTEXT_TOKEN' => $contextToken,
        ];
        $body = null;
        if (null !== $json) {
            $server['CONTENT_TYPE'] = 'application/json';
            $body = json_encode($json, \JSON_THROW_ON_ERROR);
        }

        $this->browser->getCookieJar()->clear();
        $this->browser->request($method, $this->ucpDomain.$path, [], [], $server, $body);

        return $this->browser->getResponse();
    }

    private function completionPath(string $checkoutId): mixed
    {
        return static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT completion_path FROM swag_agentic_commerce_ucp_checkout_completion WHERE checkout_id = :checkoutId',
            ['checkoutId' => $checkoutId],
        );
    }

    private function completionRows(string $checkoutId): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM swag_agentic_commerce_ucp_checkout_completion WHERE checkout_id = :checkoutId',
            ['checkoutId' => $checkoutId],
        );
    }
}
