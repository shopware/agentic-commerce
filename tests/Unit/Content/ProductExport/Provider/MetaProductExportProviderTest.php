<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Tests\Unit\Content\ProductExport\Provider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\AgenticCommerce\Content\ProductExport\Provider\MetaProductExportProvider;
use Swag\AgenticCommerce\SwagAgenticCommerce;
use Swag\AgenticCommerce\Tests\TestGenerator as Generator;

/**
 * @internal
 */
#[CoversClass(MetaProductExportProvider::class)]
class MetaProductExportProviderTest extends TestCase
{
    private const DOMAIN = SwagAgenticCommerce::META_PRODUCT_EXPORT_CONFIG_DOMAIN;

    public function testGetTechnicalNameReturnsMeta(): void
    {
        $provider = new MetaProductExportProvider($this->createMock(SystemConfigService::class));

        static::assertSame('meta', $provider->getTechnicalName());
    }

    public function testExtendRenderContextWithoutConfigurationMapsNoVariantProperty(): void
    {
        $salesChannelId = Uuid::randomHex();

        $renderContext = $this->createProvider([], $salesChannelId)->extendRenderContext(
            $this->createProductExport($salesChannelId),
            $this->createSalesChannelContext(),
            ['existing' => 'value']
        );

        static::assertSame('value', $renderContext['existing']);
        static::assertInstanceOf(ArrayStruct::class, $renderContext['provider']);
        static::assertSame('meta', $renderContext['provider']->get('name'));
        static::assertSame($salesChannelId, $renderContext['provider']->get('referringSalesChannel'));
        static::assertSame([
            'color' => null,
            'size' => null,
            'gender' => null,
            'age_group' => null,
            'material' => null,
            'pattern' => null,
            'condition' => null,
            'custom_variants' => null,
        ], $renderContext['provider']->get('variantMapping'));
    }

    public function testExtendRenderContextReadsTheMetaSettingsAndDropsBlankEntries(): void
    {
        $salesChannelId = Uuid::randomHex();

        $renderContext = $this->createProvider([
            self::DOMAIN.'.variantColor' => [' color ', '', 5, 'secondary-color'],
            self::DOMAIN.'.variantSize' => [],
            self::DOMAIN.'.variantGender' => ['gender'],
            self::DOMAIN.'.variantAgeGroup' => ['age-group'],
            self::DOMAIN.'.variantMaterial' => ['material'],
            self::DOMAIN.'.variantPattern' => ['pattern'],
            self::DOMAIN.'.variantCondition' => ['condition'],
            self::DOMAIN.'.variantCustom' => ['custom_a', null, 'custom_b'],
        ], $salesChannelId)->extendRenderContext(
            $this->createProductExport($salesChannelId),
            $this->createSalesChannelContext(),
            []
        );

        static::assertInstanceOf(ArrayStruct::class, $renderContext['provider']);
        static::assertSame([
            'color' => [' color ', 'secondary-color'],
            'size' => null,
            'gender' => ['gender'],
            'age_group' => ['age-group'],
            'material' => ['material'],
            'pattern' => ['pattern'],
            'condition' => ['condition'],
            'custom_variants' => ['custom_a', 'custom_b'],
        ], $renderContext['provider']->get('variantMapping'));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createProvider(array $config, string $salesChannelId): MetaProductExportProvider
    {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects(static::once())
            ->method('getDomain')
            ->with(self::DOMAIN, $salesChannelId, true)
            ->willReturn($config);

        return new MetaProductExportProvider($systemConfigService);
    }

    private function createProductExport(string $salesChannelId): ProductExportEntity
    {
        $productExport = new ProductExportEntity();
        $productExport->setSalesChannelId($salesChannelId);

        return $productExport;
    }

    private function createSalesChannelContext(): SalesChannelContext
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());

        return Generator::generateSalesChannelContext(
            baseContext: Context::createDefaultContext(),
            salesChannel: $salesChannel
        );
    }
}
