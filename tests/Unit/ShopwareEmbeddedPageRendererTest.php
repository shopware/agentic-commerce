<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutContinueUrlBuilderInterface;
use Swag\AgenticCommerce\Ucp\Embedded\ShopwareEmbeddedPageRenderer;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Cart\Cart;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Common\Item;
use Ucp\Sdk\Domain\Common\LineItem;
use Ucp\Sdk\Domain\Common\Total;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Enum\UcpProtocolVersion;
use Ucp\Sdk\Enum\UcpResponseStatus;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Kernel\Operation\OperationCall;
use Ucp\Sdk\Kernel\Operation\OperationRegistry;
use Ucp\Sdk\Kernel\Operation\OperationResult;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Module\CartModule;
use Ucp\Sdk\Module\CheckoutModule;
use Ucp\Sdk\Protocol\Version\V20260825\ProtocolPack;
use Ucp\Sdk\Provider\CartProviderInterface;
use Ucp\Sdk\Provider\CheckoutProviderInterface;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPage;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/** @internal */
#[CoversClass(ShopwareEmbeddedPageRenderer::class)]
final class ShopwareEmbeddedPageRendererTest extends TestCase
{
    private Cart $cart;

    private Checkout $checkout;

    /** @var list<array<string, mixed>>|null messages of an error outcome the read returns instead of the resource */
    private ?array $errorMessages = null;

    private ?OperationCall $executedCall = null;

    /** @var array<string, list<array<string, mixed>>>|null the `ucp.services` of the read, as the SDK writes an embedded binding */
    private ?array $services = null;

    /** @var array<string, string> the merchant's continue URL per checkout id, as `continueUrlTemplate` yields it */
    private array $merchantContinueUrls = [];

    private OperationRegistry $operations;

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

        $this->operations = new OperationRegistry([
            new CartModule($this->createMock(CartProviderInterface::class)),
            new CheckoutModule($this->createMock(CheckoutProviderInterface::class)),
        ]);

        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../src/Resources/views', 'SwagAgenticCommerce');

        $continueUrls = $this->createMock(CheckoutContinueUrlBuilderInterface::class);
        $continueUrls->method('build')->willReturnCallback(fn (string $checkoutId, string $salesChannelId): ?string => 'sales-channel-id' === $salesChannelId ? ($this->merchantContinueUrls[$checkoutId] ?? null) : null);

        $this->renderer = new ShopwareEmbeddedPageRenderer(new Environment($loader), $continueUrls);
    }

    #[Test]
    public function itRendersTheCartTheOperationReadInItsWireShape(): void
    {
        $this->cart = new Cart('cart-id', [
            new LineItem('line-1', new Item('sku-1', 'Demo <Guitar>', 1000), 2, [new Total('total', 2000)]),
        ], 'EUR', [new Total('total', 2000, 'Order total')]);

        $response = $this->renderer->render($this->page('cart', 'cart-id', verifiedOrigin: 'https://assistant.example'));

        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertSame(CartModule::GET, $this->executedCall?->operation);
        self::assertSame('cart-id', $this->executedCall->resourceId);
        $content = (string) $response->getContent();
        self::assertStringContainsString('Demo &lt;Guitar&gt;', $content);
        self::assertStringContainsString('<span>Order total</span>', $content);
        self::assertStringContainsString('<td class="num">20.00&nbsp;EUR</td>', $content);
        self::assertStringContainsString('<span>20.00&nbsp;EUR</span>', $content);
        self::assertStringContainsString('"line_items":[{"id":"line-1","item":{"id":"sku-1"', $content);
        self::assertStringContainsString('"targetOrigin":"https:\/\/assistant.example"', $content);
    }

    #[Test]
    public function theCartPageSpeaksTheCartBindingOfTheEmbeddedProtocol(): void
    {
        $response = $this->renderer->render($this->page('cart', 'cart-id'));

        self::assertNotNull($response);
        $content = (string) $response->getContent();
        self::assertStringContainsString('"methodPrefix":"ep.cart","resourceName":"cart","nativeGlobal":"EmbeddedCartProtocol"', $content);
    }

    #[Test]
    public function theCheckoutPageSpeaksTheCheckoutBindingOfTheEmbeddedProtocol(): void
    {
        $response = $this->renderer->render($this->page('checkout', 'checkout-id'));

        self::assertNotNull($response);
        $content = (string) $response->getContent();
        self::assertStringContainsString('"methodPrefix":"ec","resourceName":"checkout","nativeGlobal":"EmbeddedCheckoutProtocol"', $content);
    }

    #[Test]
    public function theStartNotificationCarriesTheResourceWithItsUcpEnvelope(): void
    {
        $response = $this->renderer->render($this->page('checkout', 'checkout-id'));

        self::assertNotNull($response);
        self::assertStringContainsString('"resource":{"ucp":{"version":"2026-08-25","status":"success"},"id":"checkout-id"', (string) $response->getContent());
    }

    #[Test]
    public function thePageNamesTheVersionOfItsRouteAndTheVersionTheHostAskedFor(): void
    {
        $response = $this->renderer->render($this->page('checkout', 'checkout-id', Request::create('https://shop.example/ucp/embedded/checkout/checkout-id?ec_version=2026-04-08')));

        self::assertNotNull($response);
        self::assertStringContainsString('"version":"2026-08-25","requestedVersion":"2026-04-08"', (string) $response->getContent());
    }

    #[Test]
    public function aCartReadsItsVersionFromEpVersionNotEcVersion(): void
    {
        $response = $this->renderer->render($this->page('cart', 'cart-id', Request::create('https://shop.example/ucp/embedded/cart/cart-id?ec_version=2026-04-08&ep_version=2026-08-25')));

        self::assertNotNull($response);
        self::assertStringContainsString('"requestedVersion":"2026-08-25"', (string) $response->getContent());
    }

    #[Test]
    public function aLoadWithoutVersionParameterLeavesTheRequestedVersionOpen(): void
    {
        $response = $this->renderer->render($this->page('checkout', 'checkout-id'));

        self::assertNotNull($response);
        self::assertStringContainsString('"requestedVersion":null', (string) $response->getContent());
    }

    #[Test]
    public function aVersionParameterThatIsNoStringLeavesTheRequestedVersionOpen(): void
    {
        $response = $this->renderer->render($this->page('checkout', 'checkout-id', Request::create('https://shop.example/ucp/embedded/checkout/checkout-id?ec_version[]=2026-04-08')));

        self::assertNotNull($response);
        self::assertStringContainsString('"requestedVersion":null', (string) $response->getContent());
    }

    #[Test]
    public function theHostsColorSchemeOverridesTheSystemPreference(): void
    {
        $response = $this->renderer->render($this->page('checkout', 'checkout-id', Request::create('https://shop.example/ucp/embedded/checkout/checkout-id?ec_color_scheme=dark')));

        self::assertNotNull($response);
        self::assertStringContainsString('<html lang="en" data-color-scheme="dark">', (string) $response->getContent());
    }

    #[Test]
    public function aCartReadsItsColorSchemeFromEpColorScheme(): void
    {
        $response = $this->renderer->render($this->page('cart', 'cart-id', Request::create('https://shop.example/ucp/embedded/cart/cart-id?ep_color_scheme=light')));

        self::assertNotNull($response);
        self::assertStringContainsString('<html lang="en" data-color-scheme="light">', (string) $response->getContent());
    }

    #[Test]
    public function anUnsupportedColorSchemeLeavesThePageOnTheSystemPreference(): void
    {
        $response = $this->renderer->render($this->page('checkout', 'checkout-id', Request::create('https://shop.example/ucp/embedded/checkout/checkout-id?ec_color_scheme=sepia')));

        self::assertNotNull($response);
        self::assertStringContainsString('<html lang="en">', (string) $response->getContent());
    }

    #[Test]
    public function itLinksTheCheckoutToItsContinueUrlWithoutLeakingTheReferrer(): void
    {
        $response = $this->renderer->render($this->page('checkout', 'checkout-id'));

        self::assertNotNull($response);
        $content = (string) $response->getContent();
        self::assertStringContainsString('<h1>Checkout session</h1>', $content);
        self::assertStringContainsString('ready_for_complete', $content);
        // The embedded URL carries the ec_auth token; without noreferrer, clicking the
        // CTA leaks it to the continue_url host, which is not restricted to our domain.
        self::assertStringContainsString('rel="noopener noreferrer" href="https://shop.example/checkout/confirm"', $content);
    }

    #[Test]
    public function aCheckoutOfferedForEmbeddingLinksTheMerchantsContinueUrlInsteadOfThisPage(): void
    {
        $this->checkout = new Checkout('checkout-id', CheckoutStatus::Incomplete, 'EUR', [], [new Total('total', 0)], [], continueUrl: 'https://shop.example/ucp/embedded/checkout/checkout-id?ec_auth=v1.a.b');
        $this->services = ['dev.ucp.shopping' => [['version' => '2026-08-25', 'transport' => 'embedded', 'config' => ['delegate' => []]]]];
        $this->merchantContinueUrls = ['checkout-id' => 'https://shop.example/continue/checkout-id'];

        $response = $this->renderer->render($this->page('checkout', 'checkout-id'));

        self::assertNotNull($response);
        self::assertStringContainsString('href="https://shop.example/continue/checkout-id">Continue checkout</a>', (string) $response->getContent());
    }

    #[Test]
    public function aSessionErrorOfACheckoutOfferedForEmbeddingHandsTheBuyerToTheMerchantsContinueUrl(): void
    {
        $this->checkout = new Checkout('checkout-id', CheckoutStatus::Incomplete, 'EUR', [], [new Total('total', 0)], [], continueUrl: 'https://shop.example/ucp/embedded/checkout/checkout-id?ec_auth=v1.a.b');
        $this->services = ['dev.ucp.shopping' => [['version' => '2026-08-25', 'transport' => 'embedded', 'config' => ['delegate' => []]]]];
        $this->merchantContinueUrls = ['checkout-id' => 'https://shop.example/continue/checkout-id'];

        $response = $this->renderer->render($this->page('checkout', 'checkout-id'));

        self::assertNotNull($response);
        self::assertStringContainsString('"continueUrl":"https:\/\/shop.example\/continue\/checkout-id"', (string) $response->getContent());
    }

    #[Test]
    public function aCheckoutOfferedForEmbeddingWithoutAMerchantContinueUrlHasNoContinueLink(): void
    {
        $this->checkout = new Checkout('checkout-id', CheckoutStatus::Incomplete, 'EUR', [], [new Total('total', 0)], [], continueUrl: 'https://shop.example/ucp/embedded/checkout/checkout-id?ec_auth=v1.a.b');
        $this->services = ['dev.ucp.shopping' => [['version' => '2026-08-25', 'transport' => 'embedded', 'config' => ['delegate' => []]]]];

        $response = $this->renderer->render($this->page('checkout', 'checkout-id'));

        self::assertNotNull($response);
        self::assertStringNotContainsString('Continue checkout</a>', (string) $response->getContent());
    }

    #[Test]
    public function anOriginLessLoadDoesNotAssumeTheShopIsTheParent(): void
    {
        $response = $this->renderer->render($this->page('cart', 'cart-id'));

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

        $response = $this->renderer->render($this->page('cart', 'cart-id', $request));

        self::assertNotNull($response);
        self::assertStringContainsString('"allowedOrigins":["https:\/\/trusted-host.example"]', (string) $response->getContent());
    }

    #[Test]
    public function aResourceTheOperationDoesNotFindIsANotFoundForTheController(): void
    {
        $this->errorMessages = [['type' => 'error', 'code' => 'not_found', 'content' => 'Not found.', 'severity' => 'unrecoverable']];

        $this->expectException(ResourceNotFoundException::class);

        $this->renderer->render($this->page('checkout', 'missing'));
    }

    #[Test]
    public function anyOtherBusinessOutcomeOfTheReadIsAnInternalError(): void
    {
        $this->errorMessages = [['type' => 'error', 'code' => 'out_of_stock', 'content' => 'Gone.', 'severity' => 'recoverable']];

        $this->expectException(\UnexpectedValueException::class);

        $this->renderer->render($this->page('checkout', 'checkout-id'));
    }

    #[Test]
    public function anUnauthenticatedLoadReachesTheControllerAsAccessDenied(): void
    {
        try {
            $this->renderer->render($this->page('checkout', 'checkout-id', authenticated: false));
            self::fail('The unauthenticated read was rendered.');
        } catch (UcpProtocolException $refusal) {
            self::assertSame(ProtocolErrorCode::AccessDenied, $refusal->errorCode);
        }

        self::assertNull($this->executedCall);
    }

    #[Test]
    public function itLeavesThePaymentActionPageToTheSdk(): void
    {
        self::assertNull($this->renderer->render($this->page('payment-action', 'checkout-id')));
    }

    private function page(string $type, string $id, ?Request $request = null, ?string $verifiedOrigin = null, bool $authenticated = true): EmbeddedPage
    {
        $request ??= Request::create(\sprintf('https://shop.example/ucp/embedded/%s/%s', $type, $id));
        $context = new RequestContext(
            Transport::Embedded,
            (new SymfonyHttpBridge())->toSdkRequest($request, false),
            RuntimeConfig::builder('https://shop.example')->withTenantId('sales-channel-id')->build(),
            'request-id',
            UcpProtocolVersion::V20260825,
            new ProtocolPack(),
        );

        return new EmbeddedPage($type, $id, $request, $context, $verifiedOrigin, $this->read(...), $authenticated);
    }

    private function read(OperationCall $call, RequestContext $context): OperationResult
    {
        $this->executedCall = $call;
        $definition = $this->operations->get($call->operation);
        self::assertNotNull($definition);
        $envelope = ['ucp' => ['version' => $context->version()->value, 'status' => 'success', ...(null !== $this->services ? ['services' => $this->services] : [])]];

        if (null !== $this->errorMessages) {
            return new OperationResult($definition, [...$envelope, 'messages' => $this->errorMessages], 200, UcpResponseStatus::Error);
        }

        $resource = CartModule::GET === $call->operation ? $this->cart : $this->checkout;

        return new OperationResult($definition, [...$envelope, ...$context->requirePack()->wireEncoder()->encode($definition, $resource)]);
    }
}
