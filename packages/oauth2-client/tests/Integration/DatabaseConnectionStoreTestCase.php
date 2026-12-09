<?php

declare(strict_types=1);

/**
 * The database store meets the store contract on a real database.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Integration;

use PHPdot\Database\DatabaseConnection;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Contract\ConnectionStoreInterface;
use PHPdot\OAuth2\Client\Store\ConnectionSchema;
use PHPdot\OAuth2\Client\Store\DatabaseConnectionStore;
use PHPdot\OAuth2\Client\Tests\Support\ConnectionStoreContract;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

abstract class DatabaseConnectionStoreTestCase extends ConnectionStoreContract
{
    private DatabaseConnection|null $connection = null;

    private DatabaseConnection|null $second = null;

    abstract protected function createConnection(): DatabaseConnection;

    /**
     * Whether a second connection reaches the same rows; an in-memory database has only one.
     */
    protected function shared(): bool
    {
        return true;
    }

    protected function setting(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected function store(): ConnectionStoreInterface
    {
        return new DatabaseConnectionStore($this->database(), self::config());
    }

    protected function another(): ConnectionStoreInterface
    {
        if (!$this->shared()) {
            return $this->store();
        }

        $this->database();

        return new DatabaseConnectionStore($this->second ??= $this->createConnection(), self::config());
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            new ConnectionSchema($this->connection, self::config())->drop();
        }
    }

    #[Test]
    public function installingTwiceIsHarmless(): void
    {
        $schema = new ConnectionSchema($this->database(), self::config());
        $this->store()->save(self::connection('c1'), self::NOW);
        $schema->install();

        self::assertTrue($schema->installed());
        self::assertNotNull($this->store()->find('c1'));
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

        $schema = new ConnectionSchema($connection, self::config());
        $schema->drop();
        $schema->install();

        return $this->connection = $connection;
    }

    private static function config(): OAuth2ClientConfig
    {
        return new OAuth2ClientConfig(table: 'oauth_connections_test');
    }
}
