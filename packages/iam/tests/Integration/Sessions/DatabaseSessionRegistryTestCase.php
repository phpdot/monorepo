<?php

declare(strict_types=1);

/**
 * The database registry meets the registry contract on a real database.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\Sessions;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\SessionRegistryContract;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

abstract class DatabaseSessionRegistryTestCase extends SessionRegistryContract
{
    private DatabaseConnection|null $connection = null;

    abstract protected function createConnection(): DatabaseConnection;

    protected function setting(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected function registry(): SessionRegistryInterface
    {
        return new DatabaseSessionRegistry($this->database(), $this->clock, self::config());
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            while ($this->connection->transactionLevel() > 0) {
                $this->connection->rollBack();
            }

            new IamTables($this->connection, self::config())->drop();
        }
    }

    #[Test]
    public function openingJoinsTheCallersTransaction(): void
    {
        $registry = $this->registry();
        $database = $this->database();

        $database->beginTransaction();
        $undone = $registry->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600);
        $database->rollBack();

        self::assertNull($registry->find($undone), 'the caller decided the sign-in did not happen');

        $kept = $database->transaction(static fn(): string => $registry->open('ada', 'user', self::laptop(), 'token-2', 'password', 3600));

        self::assertNotNull($registry->find($kept));
    }

    #[Test]
    public function theWrittenMigrationCreatesTheTablesAndTakesThemAway(): void
    {
        $database = $this->database();
        $table = self::config()->tablePrefix . 'sessions';
        $columns = $database->schema()->getColumnListing($table);

        self::assertContains('agent', $columns);
        self::assertNotContains('device_label', $columns, 'a device is read from its agent, never stored as a sentence');
        self::assertNotNull($this->registry()->find($this->registry()->open('ada', 'user', self::laptop(), 'token-1', 'password', 3600)));

        new IamTables($database, self::config())->drop();

        self::assertFalse($database->schema()->hasTable($table));
        self::assertFalse($database->schema()->hasTable(self::config()->tablePrefix . 'signin_links'));
    }

    private function database(): DatabaseConnection
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        try {
            $connection = $this->createConnection();
            $connection->select('SELECT 1');
        } catch (Throwable $unreachable) {
            if (getenv('DB_TESTS_REQUIRED') === '1') {
                self::fail('database unreachable: ' . $unreachable->getMessage());
            }

            self::markTestSkipped('database unreachable: ' . $unreachable->getMessage());
        }

        $schema = new IamTables($connection, self::config());
        $schema->drop();
        $schema->create();

        return $this->connection = $connection;
    }

    private static function config(): IamConfig
    {
        return new IamConfig(tablePrefix: 'iam_test_');
    }
}
