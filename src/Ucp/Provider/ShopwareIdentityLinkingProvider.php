<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Provider;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Identity\UcpOAuthScopeRegistry;
use Ucp\Sdk\Domain\Capability\OAuthServerMetadata;
use Ucp\Sdk\Domain\Capability\ProtectedResourceMetadata;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\IdentityLinkingProviderInterface;

/**
 * The sales channel is its own OAuth 2.0 authorization server, at the SDK's `/ucp/v1/oauth/*`
 * endpoints under the channel's UCP base URI; {@see ShopwareIdentityLinkingAuthorization} answers them.
 *
 * Clients are public: the platform's client id is its profile URL and PKCE is what binds the code
 * to it, so the token endpoint takes no client authentication. Only `authorization_code` is
 * advertised, because the SDK's token endpoint refuses every other grant.
 *
 * No scope is declared in the capability config. The spec reads a listed scope as "its operations
 * need user authentication", and no operation of this plugin checks a bearer token yet.
 *
 * @internal
 */
#[Package('framework')]
final class ShopwareIdentityLinkingProvider implements IdentityLinkingProviderInterface
{
    public function __construct(
        private readonly UcpOAuthScopeRegistry $scopeRegistry,
    ) {
    }

    public function authorizationServerMetadata(RequestContext $context): OAuthServerMetadata
    {
        $issuer = $context->config->protocol->baseUri;

        return new OAuthServerMetadata(
            issuer: $issuer,
            authorizationEndpoint: $issuer.'/ucp/v1/oauth/authorize',
            tokenEndpoint: $issuer.'/ucp/v1/oauth/token',
            scopesSupported: $this->scopeRegistry->supported(),
            grantTypesSupported: ['authorization_code'],
            tokenEndpointAuthMethodsSupported: ['none'],
        );
    }

    public function protectedResourceMetadata(RequestContext $context): ProtectedResourceMetadata
    {
        $issuer = $context->config->protocol->baseUri;

        return new ProtectedResourceMetadata($issuer, [$issuer], $this->scopeRegistry->supported());
    }

    public function scopes(RequestContext $context): array
    {
        return [];
    }

    public function providers(RequestContext $context): array
    {
        return [];
    }
}
