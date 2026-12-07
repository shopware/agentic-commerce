<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Embedded;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedAuthToken;
use Swag\AgenticCommerce\Ucp\Embedded\ShopwareEmbeddedPageAuthenticator;
use Symfony\Component\HttpFoundation\Request;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\Operation\OperationCall;
use Ucp\Sdk\Kernel\Operation\OperationResult;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPage;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/** @internal */
#[CoversClass(ShopwareEmbeddedPageAuthenticator::class)]
final class ShopwareEmbeddedPageAuthenticatorTest extends TestCase
{
    private EmbeddedAuthToken $tokens;

    private ShopwareEmbeddedPageAuthenticator $authenticator;

    private ?string $tenantId = 'sales-channel-1';

    protected function setUp(): void
    {
        $this->tokens = new EmbeddedAuthToken('app-secret');
        $this->authenticator = new ShopwareEmbeddedPageAuthenticator($this->tokens);
    }

    #[Test]
    public function aLoadWithTheTokenOfItsPageIsAuthenticated(): void
    {
        $token = $this->tokens->issue('sales-channel-1', 'checkout', 'checkout-1')->token;

        self::assertTrue($this->authenticator->authenticate($this->page('checkout', 'checkout-1', ['ec_auth' => $token])));
    }

    #[Test]
    public function aCartPageReadsItsTokenFromEpAuth(): void
    {
        $token = $this->tokens->issue('sales-channel-1', 'cart', 'cart-1')->token;

        self::assertTrue($this->authenticator->authenticate($this->page('cart', 'cart-1', ['ep_auth' => $token])));
    }

    #[Test]
    public function aCartPageDoesNotAcceptItsTokenInEcAuth(): void
    {
        $token = $this->tokens->issue('sales-channel-1', 'cart', 'cart-1')->token;

        self::assertFalse($this->authenticator->authenticate($this->page('cart', 'cart-1', ['ec_auth' => $token])));
    }

    #[Test]
    public function aCheckoutPageDoesNotAcceptItsTokenInEpAuth(): void
    {
        $token = $this->tokens->issue('sales-channel-1', 'checkout', 'checkout-1')->token;

        self::assertFalse($this->authenticator->authenticate($this->page('checkout', 'checkout-1', ['ep_auth' => $token])));
    }

    #[Test]
    public function aLoadWithoutATokenIsNotAuthenticated(): void
    {
        self::assertFalse($this->authenticator->authenticate($this->page('checkout', 'checkout-1', [])));
        self::assertFalse($this->authenticator->authenticate($this->page('checkout', 'checkout-1', ['ec_auth' => ''])));
        self::assertFalse($this->authenticator->authenticate($this->page('checkout', 'checkout-1', ['ec_auth' => ['not', 'a', 'string']])));
    }

    #[Test]
    public function aTokenOfAnotherSalesChannelIsNotAuthenticated(): void
    {
        $token = $this->tokens->issue('sales-channel-2', 'checkout', 'checkout-1')->token;

        self::assertFalse($this->authenticator->authenticate($this->page('checkout', 'checkout-1', ['ec_auth' => $token])));
    }

    #[Test]
    public function aLoadWithoutASalesChannelIsNotAuthenticated(): void
    {
        $this->tenantId = null;
        $token = $this->tokens->issue('sales-channel-1', 'checkout', 'checkout-1')->token;

        self::assertFalse($this->authenticator->authenticate($this->page('checkout', 'checkout-1', ['ec_auth' => $token])));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function page(string $type, string $id, array $query): EmbeddedPage
    {
        $request = Request::create(\sprintf('https://shop.example/ucp/embedded/%s/%s', $type, $id), parameters: $query);
        $builder = RuntimeConfig::builder('https://shop.example');
        $config = (null === $this->tenantId ? $builder : $builder->withTenantId($this->tenantId))->build();
        $context = new RequestContext(Transport::Embedded, (new SymfonyHttpBridge())->toSdkRequest($request, false), $config, 'request-id');

        return new EmbeddedPage($type, $id, $request, $context, null, static fn (OperationCall $call, RequestContext $context): OperationResult => throw new \LogicException('The authenticator must not read the page.'));
    }
}
