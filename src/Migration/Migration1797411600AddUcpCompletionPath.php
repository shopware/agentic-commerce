<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/** @internal */
final class Migration1797411600AddUcpCompletionPath extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797411600;
    }

    public function update(Connection $connection): void
    {
        $table = 'swag_agentic_commerce_ucp_checkout_completion';
        $exists = $connection->fetchOne(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, 'completion_path'],
        );
        if (false === $exists) {
            $connection->executeStatement(
                'ALTER TABLE `swag_agentic_commerce_ucp_checkout_completion` ADD COLUMN `completion_path` VARCHAR(24) NULL',
            );
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
