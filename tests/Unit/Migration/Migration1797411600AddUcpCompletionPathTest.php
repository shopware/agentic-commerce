<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Migration\Migration1797411600AddUcpCompletionPath;

/**
 * @internal
 */
#[CoversClass(Migration1797411600AddUcpCompletionPath::class)]
final class Migration1797411600AddUcpCompletionPathTest extends TestCase
{
    public function testCreationTimestampMatchesClassName(): void
    {
        static::assertSame(1797411600, (new Migration1797411600AddUcpCompletionPath())->getCreationTimestamp());
    }

    public function testUpdateAddsTheNullableCompletionPathColumn(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $connection->expects(static::once())
            ->method('executeStatement')
            ->with('ALTER TABLE `swag_agentic_commerce_ucp_checkout_completion` ADD COLUMN `completion_path` VARCHAR(24) NULL');

        (new Migration1797411600AddUcpCompletionPath())->update($connection);
    }

    public function testUpdateLeavesAnExistingCompletionPathColumnAlone(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())
            ->method('fetchOne')
            ->with(static::anything(), ['swag_agentic_commerce_ucp_checkout_completion', 'completion_path'])
            ->willReturn('1');
        $connection->expects(static::never())->method('executeStatement');

        (new Migration1797411600AddUcpCompletionPath())->update($connection);
    }

    public function testUpdateDestructiveIsNoOp(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::never())->method('executeStatement');

        (new Migration1797411600AddUcpCompletionPath())->updateDestructive($connection);
    }
}
