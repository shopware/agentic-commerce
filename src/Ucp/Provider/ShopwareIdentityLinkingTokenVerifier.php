<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Provider;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Identity\DoctrineDbalUcpOAuthStore;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Ucp\Sdk\Domain\Capability\BuyerIdentity;
use Ucp\Sdk\Domain\Profile\PlatformProfile;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\IdentityLinkingTokenVerifierInterface;

/**
 * Verifies the access tokens {@see ShopwareIdentityLinkingAuthorization} issues. They are opaque and
 * stored hashed, so the stored row stands in for the signature, issuer, audience and expiry checks:
 * a token is valid while its row exists, has not expired and belongs to the sales channel the
 * request was made to.
 *
 * The token must also have been issued to the platform making the request. The client id is the
 * platform's profile URL, so it has to share the origin of the profile the request was
 * authenticated with; a request without one cannot prove that and is refused.
 *
 * @internal
 */
#[Package('framework')]
final class ShopwareIdentityLinkingTokenVerifier implements IdentityLinkingTokenVerifierInterface
{
    public function __construct(
        private readonly SalesChannelContextResolver $contextResolver,
        private readonly DoctrineDbalUcpOAuthStore $oauthStore,
    ) {
    }

    public function verifyAccessToken(#[\SensitiveParameter] string $accessToken, RequestContext $context): ?BuyerIdentity
    {
        $token = $this->oauthStore->findAccessToken(
            $accessToken,
            $this->contextResolver->resolveSalesChannel($context)->salesChannelId,
        );

        if (null === $token || !self::issuedToRequestingPlatform($token['client_id'], $context)) {
            return null;
        }

        $scopes = array_values(array_filter(explode(' ', $token['scope']), static fn (string $scope): bool => '' !== $scope));

        return new BuyerIdentity($token['subject'], $token['client_id'], $scopes);
    }

    private static function issuedToRequestingPlatform(string $clientId, RequestContext $context): bool
    {
        $profile = $context->attribute(RequestContext::ATTR_PLATFORM_PROFILE);
        if (!$profile instanceof PlatformProfile) {
            return false;
        }

        $platform = self::origin($profile->uri);

        return null !== $platform && $platform === self::origin($clientId);
    }

    private static function origin(string $uri): ?string
    {
        $parts = parse_url($uri);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ('http' === $scheme ? 80 : 443);

        return $scheme.'://'.strtolower($parts['host']).':'.$port;
    }
}
