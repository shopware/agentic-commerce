<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Embedded\ShopwareEmbeddedPageRenderer;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Cart\Cart;
use Ucp\Sdk\Domain\Cart\CartReference;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Common\Item;
use Ucp\Sdk\Domain\Common\LineItem;
use Ucp\Sdk\Domain\Common\Total;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Enum\UcpProtocolVersion;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Error\RestErrorRenderer;
use Ucp\Sdk\Kernel\Operation\OperationRegistry;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Module\CartModule;
use Ucp\Sdk\Module\CheckoutModule;
use Ucp\Sdk\Protocol\ProtocolPackRegistry;
use Ucp\Sdk\Protocol\Version\V20260408\ProtocolPack as ProtocolPack20260408;
use Ucp\Sdk\Protocol\Version\V20260825\ProtocolPack as ProtocolPack20260825;
use Ucp\Sdk\Provider\CartProviderInterface;
use Ucp\Sdk\Provider\CheckoutProviderInterface;
use Ucp\Sdk\Service\RuntimeConfigResolverInterface;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/** @internal */
#[CoversClass(ShopwareEmbeddedPageRenderer::class)]
final class ShopwareEmbeddedPageRendererTest extends TestCase
{
    private Cart $cart;

    private Checkout $checkout;

    private ?\Throwable $providerFailure = null;

    private ?RequestContext $providerContext = null;

    private ?string $requestedCartId = null;

    private ShopwareEmbeddedPageRenderer $renderer;

    protected function setUp(): void
    {
        $this->cart = new Cart('cart-id', [], 'EUR', [new Total('total', 0)]);
        $this->checkout = new Checkout(
            'checkout-id',
            CheckoutStatus::ReadyForComplete,
            'EUR',
            [new LineItem('line-1', new Item('sku-1', 'Demo Guitar', 1000), 1, [new Total('total', 1000)])],
            [new Total('total', 1000)],
            [],
            continueUrl: 'https://shop.example/checkout/confirm',
        );

        $cartProvider = $this->createMock(CartProviderInterface::class);
        $cartProvider->method('get')->willReturnCallback(function (CartReference $reference, RequestContext $context): Cart {
            $this->requestedCartId = $reference->id;
            $this->providerContext = $context;

            return null === $this->providerFailure ? $this->cart : throw $this->providerFailure;
        });

        $checkoutProvider = $this->createMock(CheckoutProviderInterface::class);
        $checkoutProvider->method('get')->willReturnCallback(function (string $id, RequestContext $context): Checkout {
            $this->providerContext = $context;

            return null === $this->providerFailure ? $this->checkout : throw $this->providerFailure;
        });

        $runtimeConfigResolver = $this->createMock(RuntimeConfigResolverInterface::class);
        $runtimeConfigResolver->method('resolve')->willReturnCallback(
            static fn (HttpRequest $request): RuntimeConfig => RuntimeConfig::builder('https://'.(parse_url($request->absoluteUri, \PHP_URL_HOST) ?: 'shop.example'))->build(),
        );

        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../src/Resources/views', 'SwagAgenticCommerce');

        $this->renderer = new ShopwareEmbeddedPageRenderer(
            $cartProvider,
            $checkoutProvider,
            new OperationRegistry([new CartModule($cartProvider), new CheckoutModule($checkoutProvider)]),
            new ProtocolPackRegistry([new ProtocolPack20260825(), new ProtocolPack20260408()]),
            $runtimeConfigResolver,
            new SymfonyHttpBridge(),
            new RestErrorRenderer(),
            new Environment($loader),
        );
    }

    #[Test]
    public function itRendersTheCartFromTheCartProviderInItsWireShape(): void
    {
        $this->cart = new Cart('cart-id', [
            new LineItem('line-1', new Item('sku-1', 'Demo <Guitar>', 1000), 2, [new Total('total', 2000)]),
        ], 'EUR', [new Total('total', 2000, 'Order total')]);
        $request = Request::create('https://shop.example/ucp/embedded/cart/cart-id', server: ['HTTP_ORIGIN' => 'https://assistant.example']);

        $response = $this->renderer->render('cart', 'cart-id', $request);

        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertSame('cart-id', $this->requestedCartId);
        $content = (string) $response->getContent();
        self::assertStringContainsString('Demo &lt;Guitar&gt;', $content);
        self::assertStringContainsString('<span>Order total</span>', $content);
        self::assertStringContainsString('<td>20.00</td>', $content);
        self::assertStringContainsString('"line_items":[{"id":"line-1","item":{"id":"sku-1"', $content);
        self::assertStringContainsString('"targetOrigin":"https:\/\/assistant.example"', $content);
        self::assertStringContainsString("emit('ucp.embedded.ready')", $content);
    }

    #[Test]
    public function itReadsTheResourceForTheRequestOnTheEmbeddedTransportAndPrimaryVersion(): void
    {
        $this->renderer->render('checkout', 'checkout-id', Request::create('https://shop.example/ucp/embedded/checkout/checkout-id'));

        self::assertNotNull($this->providerContext);
        self::assertSame(Transport::Embedded, $this->providerContext->transport);
        self::assertSame('https://shop.example/ucp/embedded/checkout/checkout-id', $this->providerContext->request->absoluteUri);
        self::assertSame(UcpProtocolVersion::V20260825, $this->providerContext->requirePack()->version());
    }

    #[Test]
    public function itEncodesWithThePackOfTheVersionedEmbeddedRoute(): void
    {
        $request = Request::create('https://shop.example/ucp/2026-04-08/embedded/checkout/checkout-id');
        $request->attributes->set('_ucp_version', '2026-04-08');

        $this->renderer->render('checkout', 'checkout-id', $request);

        self::assertNotNull($this->providerContext);
        self::assertSame(UcpProtocolVersion::V20260408, $this->providerContext->requirePack()->version());
    }

    #[Test]
    public function itLinksTheCheckoutToItsContinueUrlWithoutLeakingTheReferrer(): void
    {
        $response = $this->renderer->render('checkout', 'checkout-id', Request::create('https://shop.example/ucp/embedded/checkout/checkout-id'));

        self::assertNotNull($response);
        $content = (string) $response->getContent();
        self::assertStringContainsString('<h1>Checkout session</h1>', $content);
        self::assertStringContainsString('ready_for_complete', $content);
        // The embedded URL carries the checkout token; without noreferrer, clicking the
        // CTA leaks it to the continue_url host, which is not restricted to our domain.
        self::assertStringContainsString('rel="noopener noreferrer" href="https://shop.example/checkout/confirm"', $content);
    }

    #[Test]
    public function anOriginLessLoadDoesNotAssumeTheShopIsTheParent(): void
    {
        $response = $this->renderer->render('cart', 'cart-id', Request::create('https://shop.example/ucp/embedded/cart/cart-id'));

        self::assertNotNull($response);
        $content = (string) $response->getContent();
        self::assertStringContainsString('"targetOrigin":null', $content);
        self::assertStringContainsString('"allowedOrigins":[]', $content);
    }

    #[Test]
    public function itPassesTheAllowedOriginsTheListenerResolvedToThePage(): void
    {
        $request = Request::create('https://shop.example/ucp/embedded/cart/cart-id');
        $request->attributes->set('ucp_embedded_allowed_origins', ['https://trusted-host.example']);

        $response = $this->renderer->render('cart', 'cart-id', $request);

        self::assertNotNull($response);
        self::assertStringContainsString('"allowedOrigins":["https:\/\/trusted-host.example"]', (string) $response->getContent());
    }

    #[Test]
    public function anUnknownResourceAnswersTheUcpNotFoundError(): void
    {
        $this->providerFailure = ResourceNotFoundException::forResource('checkout', 'missing');

        $response = $this->renderer->render('checkout', 'missing', Request::create('https://shop.example/ucp/embedded/checkout/missing'));

        self::assertNotNull($response);
        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('"code":"not_found"', (string) $response->getContent());
    }

    #[Test]
    public function itLeavesThePaymentActionPageToTheSdk(): void
    {
        self::assertNull($this->renderer->render('payment-action', 'checkout-id', Request::create('https://shop.example/ucp/embedded/payment-action/checkout-id')));
    }
}
