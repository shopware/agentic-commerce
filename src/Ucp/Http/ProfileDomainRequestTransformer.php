<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Http;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RequestTransformerInterface;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Storefront\Framework\Routing\Exception\SalesChannelMappingException;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Storefront refuses every path but an API one on a host that is no sales channel domain. For
 * the UCP routes on a profile domain, this hands the request on as its sales channel's instead,
 * without a domain.
 *
 * @see docs/shopware-version-differences.md
 *
 * @internal
 */
#[Package('framework')]
final class ProfileDomainRequestTransformer implements RequestTransformerInterface
{
    private const UCP_PATH_PREFIXES = [
        '/.well-known/ucp/',
        '/.well-known/agent-card.json/',
        '/.well-known/oauth-authorization-server/',
        '/.well-known/oauth-protected-resource/',
        '/ucp/',
    ];

    public function __construct(
        private readonly RequestTransformerInterface $decorated,
        private readonly SalesChannelDomainResolver $domainResolver,
    ) {
    }

    public function transform(Request $request): Request
    {
        try {
            return $this->decorated->transform($request);
        } catch (SalesChannelMappingException $exception) {
            if (!self::isUcpPath($request->getPathInfo())) {
                throw $exception;
            }

            $channel = $this->domainResolver->resolveByRequest($request);
            // A resolution with a domain would have been the Storefront's to make.
            if (null === $channel || null !== $channel->domainId) {
                throw $exception;
            }

            $transformed = clone $request;
            $absoluteBaseUrl = rtrim($request->getSchemeAndHttpHost().$request->getBasePath(), '/');
            $transformed->attributes->set(RequestTransformer::SALES_CHANNEL_BASE_URL, '');
            $transformed->attributes->set(RequestTransformer::SALES_CHANNEL_ABSOLUTE_BASE_URL, $absoluteBaseUrl);
            $transformed->attributes->set(RequestTransformer::STOREFRONT_URL, $absoluteBaseUrl);
            $transformed->attributes->set(RequestTransformer::SALES_CHANNEL_RESOLVED_URI, $request->getPathInfo());
            $transformed->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, $channel->salesChannelId);
            $transformed->attributes->set(SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST, true);

            return $transformed;
        }
    }

    public function extractInheritableAttributes(Request $sourceRequest): array
    {
        return $this->decorated->extractInheritableAttributes($sourceRequest);
    }

    private static function isUcpPath(string $pathInfo): bool
    {
        $pathInfo = '/'.trim($pathInfo, '/').'/';

        foreach (self::UCP_PATH_PREFIXES as $prefix) {
            if (str_starts_with($pathInfo, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
