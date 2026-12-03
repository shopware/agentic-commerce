<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Provider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Identity\AbstractUcpOAuthScopeProvider;
use Swag\AgenticCommerce\Ucp\Identity\UcpOAuthScopeRegistry;
use Swag\AgenticCommerce\Ucp\Provider\ShopwareIdentityLinkingProvider;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
#[CoversClass(ShopwareIdentityLinkingProvider::class)]
final class ShopwareIdentityLinkingProviderTest extends TestCase
{
    private ShopwareIdentityLinkingProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new ShopwareIdentityLinkingProvider(new UcpOAuthScopeRegistry([new class extends AbstractUcpOAuthScopeProvider {
            public function getScopes(): array
            {
                return ['com.vendor.wishlist:manage'];
            }
        }]));
    }

    #[Test]
    public function testTheChannelBaseUriIsTheIssuerOfThePluginsEndpoints(): void
    {
        static::assertSame([
            'issuer' => 'https://shop.test/de',
            'authorization_endpoint' => 'https://shop.test/de/ucp/v1/oauth/authorize',
            'token_endpoint' => 'https://shop.test/de/ucp/v1/oauth/token',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
            'revocation_endpoint' => 'https://shop.test/de/ucp/v1/oauth/revoke',
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [
                'dev.ucp.shopping.cart:manage',
                'dev.ucp.shopping.order:read',
                'dev.ucp.shopping.order:manage',
                'com.vendor.wishlist:manage',
            ],
        ], $this->provider->authorizationServerMetadata($this->context('https://shop.test/de'))->toWire());
    }

    #[Test]
    public function testTheProtectedResourceNamesTheChannelAsItsOwnAuthorizationServer(): void
    {
        $metadata = $this->provider->protectedResourceMetadata($this->context('https://shop.test/de'));

        static::assertSame('https://shop.test/de', $metadata->resource);
        static::assertSame(['https://shop.test/de'], $metadata->authorizationServers);
        static::assertContains('com.vendor.wishlist:manage', $metadata->scopesSupported);
    }

    #[Test]
    public function testNoOperationIsDeclaredAsNeedingUserAuthentication(): void
    {
        static::assertSame([], $this->provider->scopes($this->context('https://shop.test')));
    }

    #[Test]
    public function testNoExternalIdentityProviderIsTrusted(): void
    {
        static::assertSame([], $this->provider->providers($this->context('https://shop.test')));
    }

    private function context(string $baseUri): RequestContext
    {
        return new RequestContext(
            Transport::Rest,
            new HttpRequest('GET', 'https://shop.test/.well-known/oauth-authorization-server'),
            RuntimeConfig::builder($baseUri)->build(),
            'request-id',
        );
    }
}
