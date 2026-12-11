<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The sales channel a UCP request addresses: the one whose domain its URI matches, except on a
 * request sent straight to `/store-api/_mcp`. The Store API authenticates that one from
 * `sw-access-key`, so the host must not select another channel, or another channel's config. Behind
 * `/ucp/mcp` the proxy resolves the host itself and passes that channel's key on.
 *
 * @internal
 */
#[Package('checkout')]
final class RequestSalesChannelResolver
{
    private const STORE_API_MCP_PATH = '/store-api/_mcp';

    public function __construct(
        private readonly SalesChannelDomainResolver $domainResolver,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * On `/store-api/_mcp`, a channel without a domain resolves without one and with an empty base
     * URL, which only a configured `profileDomain` can serve.
     */
    public function resolve(string $absoluteUri): ?SalesChannelResolution
    {
        $resolution = $this->domainResolver->resolveByAbsoluteUri($absoluteUri);
        $storeApiMcpRequest = $this->storeApiMcpRequest();
        $accessKeySalesChannelId = self::id($storeApiMcpRequest?->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID));

        if (null === $storeApiMcpRequest || null === $accessKeySalesChannelId || $resolution?->salesChannelId === $accessKeySalesChannelId) {
            return $resolution;
        }

        return $this->domainResolver->resolveDomainOf(
            $accessKeySalesChannelId,
            self::id($storeApiMcpRequest->headers->get(PlatformRequest::HEADER_LANGUAGE_ID)),
            self::id($storeApiMcpRequest->headers->get(PlatformRequest::HEADER_CURRENCY_ID)),
        ) ?? new SalesChannelResolution($accessKeySalesChannelId, '');
    }

    private function storeApiMcpRequest(): ?Request
    {
        $mainRequest = $this->requestStack->getMainRequest();

        return null !== $mainRequest && self::STORE_API_MCP_PATH === $mainRequest->getPathInfo() ? $mainRequest : null;
    }

    private static function id(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? strtolower($value) : null;
    }
}
