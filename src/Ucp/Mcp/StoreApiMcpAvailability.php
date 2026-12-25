<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Mcp;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;

/**
 * Whether core answers `/store-api/_mcp`, which `/ucp/mcp` forwards to, for one sales channel.
 *
 * @internal
 */
#[Package('framework')]
final class StoreApiMcpAvailability
{
    public function __construct(
        private readonly ShopwareVersionDetector $versionDetector,
        private readonly SystemConfigService $systemConfigService,
        private readonly string $coreController = 'Shopware\\Core\\Framework\\Mcp\\Controller\\StoreApiMcpServerController',
    ) {
    }

    public function isAvailable(?string $salesChannelId): bool
    {
        if (!$this->versionDetector->supportsStoreApiMcp()) {
            return false;
        }

        // Core without this constant has no switch, and its endpoint always answers.
        $switch = $this->coreController.'::CONFIG_KEY_ENABLED';
        if (!\defined($switch)) {
            return true;
        }

        $configKey = \constant($switch);

        return \is_string($configKey) && $this->systemConfigService->getBool($configKey, $salesChannelId);
    }
}
