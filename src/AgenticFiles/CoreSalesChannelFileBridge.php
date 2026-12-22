<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\AgenticFiles;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\AgenticCommerce\System\SalesChannel\AbstractSalesChannelTypeResolver;
use Swag\AgenticCommerce\System\SalesChannel\SalesChannelTypeClassification;

/** @internal */
#[Package('discovery')]
final class CoreSalesChannelFileBridge implements AgenticFilesCoreBridgeInterface
{
    private const FILE_FAMILY = 'agentic';
    private const UCP_CONFIG_TABLE = 'swag_agentic_commerce_ucp_config';

    /**
     * @var list<string>
     */
    private const FILE_NAMES = [
        'llms.txt',
        'agents.md',
        '.well-known/ai-catalog.json',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly CoreSalesChannelFileFeature $feature,
        private readonly ?AbstractSalesChannelTypeResolver $salesChannelTypeResolver = null,
    ) {
    }

    public function initializeForSalesChannel(string $salesChannelId): void
    {
        if (!$this->feature->isDatabaseReady($this->connection) || !Uuid::isValid($salesChannelId)) {
            return;
        }

        foreach (self::FILE_NAMES as $fileName) {
            $this->createMissingFile($salesChannelId, $fileName);
        }
    }

    public function syncActiveUcpSalesChannels(): void
    {
        if (!$this->feature->isDatabaseReady($this->connection) || !$this->ucpConfigTableExists()) {
            return;
        }

        foreach ($this->loadActiveUcpSalesChannelIds() as $salesChannelId) {
            $this->initializeForSalesChannel($salesChannelId);
        }
    }

    public function describeForSalesChannels(array $salesChannelIds): array
    {
        $salesChannelIds = array_values(array_filter($salesChannelIds, Uuid::isValid(...)));
        if ([] === $salesChannelIds || !$this->feature->isDatabaseReady($this->connection)) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(sales_channel_id)) AS sales_channel_id, file_name, enabled
             FROM sales_channel_file
             WHERE file_family = :file_family AND sales_channel_id IN (:ids)',
            ['file_family' => self::FILE_FAMILY, 'ids' => Uuid::fromHexToBytesList($salesChannelIds)],
            ['ids' => ArrayParameterType::BINARY],
        );

        $states = array_fill_keys($salesChannelIds, array_fill_keys(self::FILE_NAMES, 'missing'));
        foreach ($rows as $row) {
            $salesChannelId = (string) $row['sales_channel_id'];
            $fileName = (string) $row['file_name'];
            if (isset($states[$salesChannelId][$fileName])) {
                $states[$salesChannelId][$fileName] = (bool) $row['enabled'] ? 'enabled' : 'disabled';
            }
        }

        return $states;
    }

    public static function syncActiveUcpSalesChannelsWithConnection(Connection $connection): void
    {
        (new self($connection, new CoreSalesChannelFileFeature()))->syncActiveUcpSalesChannels();
    }

    private function createMissingFile(string $salesChannelId, string $fileName): void
    {
        $timestamp = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $criteria = [
            'sales_channel_id' => Uuid::fromHexToBytes($salesChannelId),
            'file_family' => self::FILE_FAMILY,
            'file_name' => $fileName,
        ];

        $exists = $this->connection->fetchOne(
            'SELECT 1 FROM sales_channel_file WHERE sales_channel_id = :sales_channel_id AND file_family = :file_family AND file_name = :file_name',
            $criteria,
        );

        if (false !== $exists) {
            return;
        }

        try {
            $this->connection->insert('sales_channel_file', [
                'id' => Uuid::randomBytes(),
                ...$criteria,
                'enabled' => true,
                'template_overrides' => null,
                'created_at' => $timestamp,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request initialized this file; preserve its configuration.
        }
    }

    private function ucpConfigTableExists(): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
            ['table' => self::UCP_CONFIG_TABLE],
        );
    }

    /**
     * @return list<string>
     */
    private function loadActiveUcpSalesChannelIds(): array
    {
        // Bypasses UcpConfigService, so the type gate has to be applied here too.
        $rows = $this->connection->fetchAllAssociative(\sprintf(
            'SELECT LOWER(HEX(config.sales_channel_id)) AS sales_channel_id,
                    LOWER(HEX(sales_channel.type_id)) AS type_id,
                    config.config_json
             FROM `%s` AS config
             INNER JOIN sales_channel ON sales_channel.id = config.sales_channel_id',
            self::UCP_CONFIG_TABLE,
        ));

        $typeIdBySalesChannelId = [];
        foreach ($rows as $row) {
            $config = json_decode((string) ($row['config_json'] ?? '{}'), true);
            if (!\is_array($config) || ($config['active'] ?? false) !== true) {
                continue;
            }

            $salesChannelId = (string) ($row['sales_channel_id'] ?? '');
            if (Uuid::isValid($salesChannelId)) {
                $typeIdBySalesChannelId[$salesChannelId] = (string) ($row['type_id'] ?? '');
            }
        }

        // Without a container (install) the built-in classification stands in for the resolver.
        $typeClassificationBySalesChannelId = null === $this->salesChannelTypeResolver
            ? array_map(SalesChannelTypeClassification::forTypeId(...), $typeIdBySalesChannelId)
            : $this->salesChannelTypeResolver->resolveMany(array_keys($typeIdBySalesChannelId));

        return array_keys(array_filter(
            $typeClassificationBySalesChannelId,
            static fn (SalesChannelTypeClassification $typeClassification): bool => $typeClassification->isTransactional(),
        ));
    }
}
