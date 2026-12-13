<?php

declare(strict_types=1);

/**
 * The database registry on PostgreSql.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\Sessions\PostgreSql;

use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Tests\Integration\Sessions\DatabaseSessionRegistryTestCase;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\Iam\Tests\Unit\Devices\DeviceLabelsTest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('pgsql')]
#[Group('integration')]
final class DatabaseSessionRegistryTest extends DatabaseSessionRegistryTestCase
{
    protected function createConnection(): DatabaseConnection
    {
        return new DatabaseConnection(new PostgresConfig(database: $this->setting('PG_DB', 'phpdot_test'), host: $this->setting('PG_HOST', '127.0.0.1'), port: (int) $this->setting('PG_PORT', '5432'), username: $this->setting('PG_USER', 'postgres'), password: $this->setting('PG_PASS', 'postgres')));
    }

    #[Test]
    public function aSchemaAlonePutsEveryTableInThatSchema(): void
    {
        $connection = $this->createConnection();
        $config = new IamConfig(tablePrefix: 'iam_schema_test.');
        $connection->schema()->dropSchemaIfExists('iam_schema_test', true);
        $connection->schema()->createSchema('iam_schema_test');

        try {
            $tables = new IamTables($connection, $config);
            $tables->create();
            $registry = new DatabaseSessionRegistry($connection, $config, clock: new TickingClock());
            $id = $registry->open('ada', 'user', new Device('01a1d13d-3514-4cba-b6d9-bacef2bba0b2', '', DeviceLabelsTest::CHROME_ON_MACOS), 'token-1', 'password', 3600);

            self::assertNotNull($registry->find($id));
            self::assertSame(['Chrome', 'macOS'], [$registry->devices('ada', 'user', '')[0]->browser, $registry->devices('ada', 'user', '')[0]->system]);
            self::assertSame(
                ['backup_codes', 'known_devices', 'passkeys', 'remember_tokens', 'sessions', 'signin_codes', 'signin_links', 'totp'],
                array_map(static fn(array $row): string => is_string($row['table_name'] ?? null) ? $row['table_name'] : '', $connection->select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'iam_schema_test' ORDER BY table_name")->all()),
            );

            $tables->drop();

            self::assertFalse($connection->schema()->hasTable('iam_schema_test.sessions'));
        } finally {
            $connection->schema()->dropSchemaIfExists('iam_schema_test', true);
        }
    }
}
