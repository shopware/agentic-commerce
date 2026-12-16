<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Config;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Http\PathPrefixRestorer;
use Swag\AgenticCommerce\Ucp\Mcp\StoreApiMcpSalesChannel;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Ucp\Sdk\Exception\ResourceNotFoundException;
use Ucp\Sdk\Model\Config\RuntimeConfiguration;
use Ucp\Sdk\Model\Http\HttpRequest;
use Ucp\Sdk\Service\RuntimeConfigurationResolverInterface;

/** @internal */
#[Package('framework')]
final class ShopwareRuntimeConfigurationResolver implements RuntimeConfigurationResolverInterface
{
    public function __construct(
        private readonly UcpConfigService $configService,
        private readonly SalesChannelDomainResolver $domainResolver,
        private readonly ShopwareVersionDetector $versionDetector,
        private readonly PathPrefixRestorer $pathPrefixRestorer,
        private readonly StoreApiMcpSalesChannel $storeApiMcpSalesChannel,
        private readonly SalesChannelViewProvider $salesChannelViewProvider,
        private readonly bool $profileFetchingDevelopmentMode = false,
    ) {
    }

    public function resolve(HttpRequest $request): RuntimeConfiguration
    {
        $resolution = $this->domainResolver->resolveByAbsoluteUri($this->pathPrefixRestorer->restore($request->absoluteUri));
        $salesChannelId = $resolution?->salesChannelId;
        $baseUri = $this->fallbackBaseUri($request->absoluteUri);
        if (null !== $resolution) {
            $baseUri = $resolution->baseUrl;
        }

        $storeApiSalesChannelId = $this->storeApiMcpSalesChannel->id();
        if (null !== $storeApiSalesChannelId && $storeApiSalesChannelId !== $salesChannelId) {
            // The host names another sales channel or none. The base URI selects the channel of
            // the cart and the fallback of the platform allowlist, so it must not come from the host.
            $salesChannelId = $storeApiSalesChannelId;
            $baseUri = $this->salesChannelViewProvider->firstDomainUrl($salesChannelId)
                ?? throw new ResourceNotFoundException('UCP needs a domain, and the sales channel of this access key has none.');
        }

        return $this->configService->getConfig($salesChannelId)
            ->toRuntimeConfiguration($baseUri, $salesChannelId, $this->versionDetector->supportsStoreApiMcp(), $this->profileFetchingDevelopmentMode);
    }

    private function fallbackBaseUri(string $absoluteUri): string
    {
        $scheme = parse_url($absoluteUri, \PHP_URL_SCHEME);
        $host = parse_url($absoluteUri, \PHP_URL_HOST);
        $port = parse_url($absoluteUri, \PHP_URL_PORT);

        if (!\is_string($scheme) || '' === $scheme || !\is_string($host) || '' === $host) {
            return '';
        }

        $authority = $host;
        if (\is_int($port)) {
            $authority .= ':'.$port;
        }

        return $scheme.'://'.$authority;
    }
}
