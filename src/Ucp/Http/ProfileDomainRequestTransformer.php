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
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelMaintenanceReader;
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
    public const ATTRIBUTE_PROFILE_DOMAIN = 'swag_ucp_profile_domain';

    // SalesChannelRequest's constants; the allowlist one exists from 6.7.13 on.
    private const MAINTENANCE_IP_ALLOWLIST = 'sw-maintenance-ip-allowlist';
    private const MAINTENANCE_IP_WHITELIST = 'sw-maintenance-ip-whitelist';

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
        private readonly SalesChannelMaintenanceReader $maintenanceReader,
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
            $transformed->attributes->set(self::ATTRIBUTE_PROFILE_DOMAIN, true);
            $this->setMaintenance($transformed, $channel->salesChannelId);

            return $transformed;
        }
    }

    public function extractInheritableAttributes(Request $sourceRequest): array
    {
        return $this->decorated->extractInheritableAttributes($sourceRequest);
    }

    /** As core's transformer on a domain, so the HTTP cache and ProfileDomainMaintenanceListener see it. */
    private function setMaintenance(Request $request, string $salesChannelId): void
    {
        $maintenance = $this->maintenanceReader->read($salesChannelId);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE, $maintenance['active']);
        if (\defined(SalesChannelRequest::class.'::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_ALLOWLIST')) {
            $request->attributes->set(self::MAINTENANCE_IP_ALLOWLIST, $maintenance['ipAllowlist']);
        }
        $request->attributes->set(self::MAINTENANCE_IP_WHITELIST, $maintenance['ipAllowlist']);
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
