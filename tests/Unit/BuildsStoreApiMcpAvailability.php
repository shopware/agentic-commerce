<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Mcp\StoreApiMcpAvailability;

/** @internal */
trait BuildsStoreApiMcpAvailability
{
    private function storeApiMcpAvailability(string $shopwareVersion): StoreApiMcpAvailability
    {
        return $this->availabilityWithSwitch($shopwareVersion, true);
    }

    private function switchedOffStoreApiMcp(): StoreApiMcpAvailability
    {
        return $this->availabilityWithSwitch('6.7.0.0', false);
    }

    private function availabilityWithSwitch(string $shopwareVersion, bool $switchedOn): StoreApiMcpAvailability
    {
        $systemConfigService = $this->createStub(SystemConfigService::class);
        $systemConfigService->method('getBool')->willReturn($switchedOn);

        return new StoreApiMcpAvailability(new ShopwareVersionDetector($shopwareVersion), $systemConfigService, SwitchableStoreApiMcpController::class);
    }
}
