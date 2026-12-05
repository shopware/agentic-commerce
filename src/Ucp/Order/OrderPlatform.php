<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Profile\PlatformProfile;
use Ucp\Sdk\Enum\UcpCapability;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * The platform that completed a checkout, as the order remembers it.
 *
 * - `$scope` is {@see PlatformProfile::scopeHash()}: a later order read is served only to the same
 *   platform (`shopping/order/index.md` "Authorization": platform credentials reach the "orders
 *   originated by the platform").
 * - `$webhookUrl` is the `webhook_url` the platform publishes in the config of its
 *   `dev.ucp.shopping.order` capability, where the business sends order events
 *   (`shopping/order/index.md` "Webhook URL Configuration"), or null when it publishes none.
 * - `$businessBaseUri` is the base URI of the business profile the platform placed the order
 *   with. The webhook names that profile in `UCP-Agent`, and the platform rejects a webhook whose
 *   signer profile does not match the order's business ("Authorization (order ownership)").
 *
 * @internal
 */
#[Package('after-sales')]
final class OrderPlatform
{
    private const MAX_URL_LENGTH = 2048;

    public function __construct(
        public readonly string $scope,
        public readonly ?string $webhookUrl,
        public readonly string $businessBaseUri,
    ) {
    }

    /**
     * Null when the request carries no platform profile, which the SDK's agent-profile stage sets
     * for every shopping operation.
     */
    public static function fromRequestContext(RequestContext $context): ?self
    {
        $profile = $context->attribute(RequestContext::ATTR_PLATFORM_PROFILE);
        if (!$profile instanceof PlatformProfile) {
            return null;
        }

        return new self($profile->scopeHash(), self::webhookUrl($profile, $context), $context->config->protocol->baseUri);
    }

    private static function webhookUrl(PlatformProfile $profile, RequestContext $context): ?string
    {
        $name = null !== $context->pack ? $context->pack->mapCapabilityName(UcpCapability::Order) : UcpCapability::Order->value;

        foreach ($profile->capabilities[$name] ?? [] as $entry) {
            $webhookUrl = $entry->config?->members['webhook_url'] ?? null;

            if (\is_string($webhookUrl) && '' !== $webhookUrl && \strlen($webhookUrl) <= self::MAX_URL_LENGTH) {
                return $webhookUrl;
            }
        }

        return null;
    }
}
