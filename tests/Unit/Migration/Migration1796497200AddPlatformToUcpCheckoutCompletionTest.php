<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Migration\Migration1796497200AddPlatformToUcpCheckoutCompletion;

/**
 * @internal
 */
#[CoversClass(Migration1796497200AddPlatformToUcpCheckoutCompletion::class)]
final class Migration1796497200AddPlatformToUcpCheckoutCompletionTest extends TestCase
{
    public function testCreationTimestampMatchesClassName(): void
    {
        static::assertSame(1796497200, (new Migration1796497200AddPlatformToUcpCheckoutCompletion())->getCreationTimestamp());
    }

    public function testUpdateAddsEveryMissingColumn(): void
    {
        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 0;
        });

        (new Migration1796497200AddPlatformToUcpCheckoutCompletion())->update($connection);

        static::assertSame([
            'ALTER TABLE `swag_agentic_commerce_ucp_checkout_completion` ADD COLUMN `platform_scope` CHAR(64) NULL DEFAULT NULL',
            'ALTER TABLE `swag_agentic_commerce_ucp_checkout_completion` ADD COLUMN `order_webhook_url` VARCHAR(2048) NULL DEFAULT NULL',
            'ALTER TABLE `swag_agentic_commerce_ucp_checkout_completion` ADD COLUMN `business_base_uri` VARCHAR(2048) NULL DEFAULT NULL',
        ], $statements);
    }

    public function testUpdateSkipsColumnsThatExist(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(static fn (string $sql, array $params): string => $params['column']);
        $connection->expects(static::never())->method('executeStatement');

        (new Migration1796497200AddPlatformToUcpCheckoutCompletion())->update($connection);
    }

    public function testUpdateDestructiveChangesNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::never())->method('executeStatement');

        (new Migration1796497200AddPlatformToUcpCheckoutCompletion())->updateDestructive($connection);
    }
}
