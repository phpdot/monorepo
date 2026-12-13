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
use PHPdot\Iam\Devices\DatabaseKnownDeviceStore;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Storage\IamMigration;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\SessionRegistryContract;
use PHPdot\Iam\Tests\Support\WrittenMigrations;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

abstract class DatabaseSessionRegistryTestCase extends SessionRegistryContract
{
    private const string DEVICE = '3b9e7f1a-0c2d-4e5f-8a6b-7c8d9e0f1a2b';

    private const string OTHER_DEVICE = '4c0f8a2b-1d3e-4f6a-9b7c-8d9e0f1a2b3c';

    private DatabaseConnection|null $connection = null;

    abstract protected function createConnection(): DatabaseConnection;

    protected function setting(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected function registry(): SessionRegistryInterface
    {
        return new DatabaseSessionRegistry($this->database(), self::config(), clock: $this->clock);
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

    #[Test]
    public function devicesKnownBeforeTheLastUseWasKeptCountFromWhenTheyWereMade(): void
    {
        $database = $this->database();
        $config = self::config();
        $table = $config->tablePrefix . 'known_devices';
        $later = WrittenMigrations::load(IamMigration::KNOWN_DEVICES_USED, IamMigration::all($config)[IamMigration::KNOWN_DEVICES_USED]);

        $later->down($database->schema());
        self::assertNotContains('used_at', $database->schema()->getColumnListing($table), 'as a project that ran only the first migration');

        $database->table($table)->insert(['id' => str_repeat('a', 32), 'identity_id' => 'ada', 'identity_type' => 'user', 'device_id' => self::DEVICE, 'carried_from' => null, 'created_at' => 1_000_000, 'forgotten_at' => null]);
        $later->up($database->schema());

        $store = new DatabaseKnownDeviceStore($database, $config);

        self::assertSame([true, false], [$store->knows('ada', 'user', self::DEVICE, 1_000_000), $store->knows('ada', 'user', self::DEVICE, 1_000_001)]);

        $store->remember('ada', 'user', self::DEVICE, 2_000_000);
        $store->carry(self::DEVICE, self::OTHER_DEVICE, 'bob', 'user', 2_500_000);

        self::assertSame([true, false], [$store->knows('ada', 'user', self::OTHER_DEVICE, 2_000_000), $store->knows('ada', 'user', self::OTHER_DEVICE, 2_000_001)], 'a carried device is as recently used as the one it came from');

        $store->forget('ada', 'user', self::DEVICE, 3_000_000);
        self::assertFalse($store->knows('ada', 'user', self::DEVICE, 0));

        $store->remember('ada', 'user', self::DEVICE, 3_100_000);
        self::assertTrue($store->knows('ada', 'user', self::DEVICE, 3_100_000), 'remembered again: known, and used now');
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
