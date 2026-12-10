<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Content\ProductExport\Provider;

use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\AgenticCommerce\SwagAgenticCommerce;

/** @internal */
#[Package('discovery')]
class MetaProductExportProvider extends AbstractAgenticCommerceProductExportProvider
{
    public function __construct(
        private readonly SystemConfigService $systemConfigService,
    ) {
    }

    public function getTechnicalName(): string
    {
        return 'meta';
    }

    protected function buildProviderContext(
        ProductExportEntity $productExport,
        SalesChannelContext $salesChannelContext,
    ): array {
        $config = $this->getSystemConfigValues($productExport);

        return [
            'variantMapping' => [
                'color' => $this->normalizeMappingValue($config, 'variantColor'),
                'size' => $this->normalizeMappingValue($config, 'variantSize'),
                'gender' => $this->normalizeMappingValue($config, 'variantGender'),
                'age_group' => $this->normalizeMappingValue($config, 'variantAgeGroup'),
                'material' => $this->normalizeMappingValue($config, 'variantMaterial'),
                'pattern' => $this->normalizeMappingValue($config, 'variantPattern'),
                'condition' => $this->normalizeMappingValue($config, 'variantCondition'),
                'custom_variants' => $this->normalizeMappingValue($config, 'variantCustom'),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $mapping
     *
     * @return list<string>|null
     */
    private function normalizeMappingValue(array $mapping, string $key): ?array
    {
        $value = $mapping[$key] ?? null;

        if (!\is_array($value) || [] === $value) {
            return null;
        }

        $normalized = array_values(array_filter(
            $value,
            static fn (mixed $entry): bool => \is_string($entry) && '' !== trim($entry),
        ));

        return [] !== $normalized ? $normalized : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function getSystemConfigValues(ProductExportEntity $productExport): array
    {
        $configDomain = SwagAgenticCommerce::META_PRODUCT_EXPORT_CONFIG_DOMAIN;
        $rawMapping = $this->systemConfigService->getDomain(
            $configDomain,
            $productExport->getSalesChannelId(),
            true
        );

        $prefix = $configDomain.'.';

        return array_combine(
            array_map(
                static fn (string $key): string => str_replace($prefix, '', $key),
                array_keys($rawMapping)
            ),
            array_values($rawMapping)
        );
    }
}
