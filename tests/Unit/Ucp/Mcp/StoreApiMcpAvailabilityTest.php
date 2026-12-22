<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Mcp;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Tests\Unit\SwitchableStoreApiMcpController;
use Swag\AgenticCommerce\Ucp\Mcp\StoreApiMcpAvailability;

/** @internal */
#[CoversClass(StoreApiMcpAvailability::class)]
final class StoreApiMcpAvailabilityTest extends TestCase
{
    private SystemConfigService&MockObject $systemConfigService;

    public static function setUpBeforeClass(): void
    {
        if (!class_exists('Shopware\\Core\\Framework\\Mcp\\Controller\\StoreApiMcpServerController')) {
            eval('namespace Shopware\\Core\\Framework\\Mcp\\Controller { final class StoreApiMcpServerController {} }');
        }
    }

    protected function setUp(): void
    {
        $this->systemConfigService = $this->createMock(SystemConfigService::class);
    }

    #[Test]
    public function testItIsAvailableWhenTheMerchantSwitchedItOnForTheSalesChannel(): void
    {
        $this->systemConfigService->expects(self::once())->method('getBool')->with(SwitchableStoreApiMcpController::CONFIG_KEY_ENABLED, 'sales-channel-id')->willReturn(true);

        self::assertTrue($this->availability(SwitchableStoreApiMcpController::class)->isAvailable('sales-channel-id'));
    }

    #[Test]
    public function testItIsUnavailableWhileTheSwitchIsOff(): void
    {
        $this->systemConfigService->expects(self::once())->method('getBool')->with(SwitchableStoreApiMcpController::CONFIG_KEY_ENABLED, 'sales-channel-id')->willReturn(false);

        self::assertFalse($this->availability(SwitchableStoreApiMcpController::class)->isAvailable('sales-channel-id'));
    }

    #[Test]
    public function testItUsesTheGlobalValueWithoutASalesChannel(): void
    {
        $this->systemConfigService->expects(self::once())->method('getBool')->with(SwitchableStoreApiMcpController::CONFIG_KEY_ENABLED, null)->willReturn(true);

        self::assertTrue($this->availability(SwitchableStoreApiMcpController::class)->isAvailable(null));
    }

    #[Test]
    public function testItIsAvailableOnACoreWithoutTheSwitch(): void
    {
        $this->systemConfigService->expects(self::never())->method('getBool');

        self::assertTrue($this->availability(\stdClass::class)->isAvailable('sales-channel-id'));
    }

    #[Test]
    public function testItIsUnavailableOnACoreWithoutStoreApiMcp(): void
    {
        $this->systemConfigService->expects(self::never())->method('getBool');

        self::assertFalse($this->availability(SwitchableStoreApiMcpController::class, '6.6.0.0')->isAvailable('sales-channel-id'));
    }

    private function availability(string $coreController, string $shopwareVersion = '6.7.0.0'): StoreApiMcpAvailability
    {
        return new StoreApiMcpAvailability(new ShopwareVersionDetector($shopwareVersion), $this->systemConfigService, $coreController);
    }
}
