<?php

declare(strict_types=1);

/**
 * The database store on SQLite.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Integration\Sqlite;

use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\OAuth2\Client\Tests\Integration\DatabaseConnectionStoreTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('sqlite')]
#[Group('integration')]
final class DatabaseConnectionStoreTest extends DatabaseConnectionStoreTestCase
{
    protected function shared(): bool
    {
        return false;
    }

    protected function createConnection(): DatabaseConnection
    {
        return new DatabaseConnection(new SqliteConfig(database: ':memory:'));
    }
}
