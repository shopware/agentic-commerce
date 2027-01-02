<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\UpdateProtection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\UpdateProtection\ObsoleteSdkTables;
use Ucp\Sdk\Symfony\Storage\SchemaBootstrapper;

/** @internal */
#[CoversClass(ObsoleteSdkTables::class)]
final class ObsoleteSdkTablesTest extends TestCase
{
    /** The primary keys of the tables at the tag 0.0.10 of ucp-php-sdk. */
    private const PRIMARY_KEYS_OF_0_0_10 = [
        'ucp_signing_keys' => ['tenant_identifier', 'kid'],
        'ucp_idempotency' => ['idempotency_key'],
        'ucp_oauth_state' => ['code_hash'],
        'ucp_platform_profile_cache' => ['uri'],
        'ucp_agent_key_directory_cache' => ['uri'],
        'ucp_negotiation_sessions' => ['id'],
        'ucp_signature_nonces' => ['scope', 'kid', 'signature_hash'],
        'ucp_discovery_windows' => ['window_start'],
        'ucp_discovery_backoff' => ['uri'],
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    public function testTheV1SchemaCanBeCreatedOverTheTablesOf0010(): void
    {
        foreach (self::PRIMARY_KEYS_OF_0_0_10 as $table => $primaryKey) {
            $this->createTable($table, $primaryKey);
        }

        ObsoleteSdkTables::dropFrom($this->connection);
        (new SchemaBootstrapper($this->connection))->ensureSchema();

        $this->connection->insert('ucp_discovery_windows', ['tenant_id' => 'channel', 'window_start' => 1, 'fetches' => 1]);
        static::assertFalse($this->connection->createSchemaManager()->tablesExist(['ucp_negotiation_sessions']));
    }

    public function testTablesOfV1KeepTheirRows(): void
    {
        (new SchemaBootstrapper($this->connection))->ensureSchema();
        $this->connection->insert('ucp_discovery_windows', ['tenant_id' => 'channel', 'window_start' => 1, 'fetches' => 1]);

        ObsoleteSdkTables::dropFrom($this->connection);

        static::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ucp_discovery_windows'));
    }

    public function testATableThatIsNotTheSdksStays(): void
    {
        $this->createTable('ucp_of_another_extension', ['id']);

        ObsoleteSdkTables::dropFrom($this->connection);

        static::assertTrue($this->connection->createSchemaManager()->tablesExist(['ucp_of_another_extension']));
    }

    /**
     * @param list<string> $primaryKey
     */
    private function createTable(string $table, array $primaryKey): void
    {
        $columns = implode(', ', array_map(static fn (string $column): string => $column.' VARCHAR(64) NOT NULL', $primaryKey));

        $this->connection->executeStatement(\sprintf('CREATE TABLE %s (%s, PRIMARY KEY (%s))', $table, $columns, implode(', ', $primaryKey)));
    }
}
