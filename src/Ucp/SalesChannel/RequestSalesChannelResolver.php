<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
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

    public function resolve(string $absoluteUri): ?SalesChannelResolution
    {
        $resolution = $this->domainResolver->resolveByAbsoluteUri($absoluteUri);
        $accessKeySalesChannelId = $this->storeApiMcpSalesChannelId();

        if (null === $accessKeySalesChannelId || $resolution?->salesChannelId === $accessKeySalesChannelId) {
            return $resolution;
        }

        return $this->domainResolver->resolveFirstDomainOf($accessKeySalesChannelId);
    }

    private function storeApiMcpSalesChannelId(): ?string
    {
        $mainRequest = $this->requestStack->getMainRequest();
        if (null === $mainRequest || self::STORE_API_MCP_PATH !== $mainRequest->getPathInfo()) {
            return null;
        }

        $salesChannelId = $mainRequest->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);

        return \is_string($salesChannelId) && '' !== $salesChannelId ? $salesChannelId : null;
    }
}
