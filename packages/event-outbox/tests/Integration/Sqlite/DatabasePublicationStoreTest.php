<?php

declare(strict_types=1);

/**
 * The database store on SQLite.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Integration\Sqlite;

use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\EventOutbox\Tests\Integration\DatabasePublicationStoreTestCase;

final class DatabasePublicationStoreTest extends DatabasePublicationStoreTestCase
{
    protected function createConnection(): DatabaseConnection
    {
        return new DatabaseConnection(new SqliteConfig(database: ':memory:'));
    }
}
