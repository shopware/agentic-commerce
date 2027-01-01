<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\UpdateProtection;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * Drops the tables UCP SDK 0.0.x created, so that the v1 schema can be created in their place.
 *
 * v1 keys every table by `tenant_id` and never changes a primary key itself. The rows are caches, short-lived
 * request state, or secrets v1 cannot decrypt, so nothing is converted.
 *
 * @internal
 */
#[Package('framework')]
final class ObsoleteSdkTables
{
    private const TABLES = [
        'ucp_signing_keys',
        'ucp_idempotency',
        'ucp_oauth_state',
        'ucp_platform_profile_cache',
        'ucp_agent_key_directory_cache',
        'ucp_negotiation_sessions',
        'ucp_signature_nonces',
        'ucp_discovery_windows',
        'ucp_discovery_backoff',
    ];

    public static function dropFrom(Connection $connection): void
    {
        $schemaManager = $connection->createSchemaManager();

        foreach (self::TABLES as $table) {
            if (!$schemaManager->tablesExist([$table])) {
                continue;
            }

            foreach ($schemaManager->listTableIndexes($table) as $index) {
                if ($index->isPrimary() && \in_array('tenant_id', array_map('strtolower', $index->getColumns()), true)) {
                    continue 2;
                }
            }

            $connection->executeStatement(\sprintf('DROP TABLE IF EXISTS `%s`', $table));
        }
    }
}
