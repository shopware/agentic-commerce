<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Records which platform completed a checkout, where it wants the order's webhooks and under which
 * business profile it placed the order.
 *
 * The order outlives the checkout session, which Shopware expires with the context after a day, so
 * the order read (`shopping/order` "Authorization": orders originated by the platform) and the
 * order webhook (`shopping/order` "Webhook URL Configuration") need this on the completion row.
 *
 * @internal
 */
final class Migration1796497200AddPlatformToUcpCheckoutCompletion extends MigrationStep
{
    private const TABLE = 'swag_agentic_commerce_ucp_checkout_completion';

    /** @var array<string, string> */
    private const COLUMNS = [
        'platform_scope' => 'ADD COLUMN `platform_scope` CHAR(64) NULL DEFAULT NULL',
        'order_webhook_url' => 'ADD COLUMN `order_webhook_url` VARCHAR(2048) NULL DEFAULT NULL',
        'business_base_uri' => 'ADD COLUMN `business_base_uri` VARCHAR(2048) NULL DEFAULT NULL',
    ];

    public function getCreationTimestamp(): int
    {
        return 1796497200;
    }

    public function update(Connection $connection): void
    {
        foreach (self::COLUMNS as $column => $definition) {
            if (false !== $connection->fetchOne(\sprintf('SHOW COLUMNS FROM `%s` LIKE :column', self::TABLE), ['column' => $column])) {
                continue;
            }

            $connection->executeStatement(\sprintf('ALTER TABLE `%s` %s', self::TABLE, $definition));
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
