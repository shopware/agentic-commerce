<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Provider;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Swag\AgenticCommerce\Ucp\Identity\DoctrineDbalUcpOAuthStore;
use Swag\AgenticCommerce\Ucp\Identity\UcpOAuthScopeRegistry;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Ucp\Sdk\Domain\Capability\OAuthAuthorizationDecision;
use Ucp\Sdk\Domain\Capability\OAuthAuthorizationRequest;
use Ucp\Sdk\Domain\Capability\OAuthGrant;
use Ucp\Sdk\Domain\Capability\OAuthTokenResponse;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\IdentityLinkingAuthorizationInterface;

/**
 * The Shopware side of the SDK's authorization code flow. The SDK owns PKCE and the single-use code;
 * this decides which redirect URIs a client may use, who the buyer is, and mints the tokens.
 *
 * A client is a platform, identified by the HTTPS URL of its profile, and may only be redirected
 * back to that origin (or to `http://localhost` while the client is local too).
 *
 * The buyer is the customer logged in to the `sw-context-token` session sent with the authorize
 * request, in the sales channel the request was made to. Anything else is refused: a headless shop
 * has no login page the SDK could send the buyer to.
 *
 * Tokens are bound to the sales channel. No refresh token is returned, because the SDK's token
 * endpoint cannot redeem one.
 *
 * @internal
 */
#[Package('framework')]
final class ShopwareIdentityLinkingAuthorization implements IdentityLinkingAuthorizationInterface
{
    public function __construct(
        private readonly SalesChannelContextResolver $contextResolver,
        private readonly DoctrineDbalUcpOAuthStore $oauthStore,
        private readonly UcpOAuthScopeRegistry $scopeRegistry,
    ) {
    }

    public function isRedirectUriAllowed(string $clientId, string $redirectUri, RequestContext $context): bool
    {
        $client = self::origin($clientId);
        $redirect = self::origin($redirectUri);

        if (null === $client || null === $redirect || 'https' !== $client['scheme']) {
            return false;
        }

        if ($redirect === $client) {
            return true;
        }

        return 'http' === $redirect['scheme'] && 'localhost' === $redirect['host'] && 'localhost' === $client['host'];
    }

    public function authorize(OAuthAuthorizationRequest $request, RequestContext $context): OAuthAuthorizationDecision
    {
        $scope = $this->scopeRegistry->normalize($request->scope);
        if (null === $scope) {
            return OAuthAuthorizationDecision::denied('invalid_scope', 'Supported scopes: '.implode(' ', $this->scopeRegistry->supported()).'.');
        }

        $token = $context->request->headers[strtolower(PlatformRequest::HEADER_CONTEXT_TOKEN)] ?? '';
        if ('' === $token) {
            return OAuthAuthorizationDecision::denied('access_denied', 'A logged-in Shopware customer context token is required.');
        }

        $salesChannelContext = $this->contextResolver->resolve($token, $context);
        $customer = $salesChannelContext->getCustomer();

        if (null === $customer || $salesChannelContext->getSalesChannelId() !== $this->contextResolver->resolveSalesChannel($context)->salesChannelId) {
            return OAuthAuthorizationDecision::denied('access_denied', 'A logged-in Shopware customer context token is required.');
        }

        return OAuthAuthorizationDecision::granted($customer->getId(), $scope);
    }

    public function issueTokens(OAuthGrant $grant, RequestContext $context): OAuthTokenResponse
    {
        $tokenSet = $this->oauthStore->issueTokenSet(
            $this->contextResolver->resolveSalesChannel($context)->salesChannelId,
            $grant->clientId,
            $grant->subject,
            $grant->scope,
        );

        return new OAuthTokenResponse($tokenSet->accessToken, $tokenSet->expiresIn, scope: $tokenSet->scope);
    }

    /**
     * @return array{scheme: string, host: string, port: int}|null
     */
    private static function origin(string $uri): ?array
    {
        $parts = parse_url($uri);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if ('https' !== $scheme && 'http' !== $scheme) {
            return null;
        }

        return [
            'scheme' => $scheme,
            'host' => strtolower($parts['host']),
            'port' => $parts['port'] ?? ('http' === $scheme ? 80 : 443),
        ];
    }
}
