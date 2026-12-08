<?php

declare(strict_types=1);

/**
 * The database registry on Sqlite.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\Sessions\Sqlite;

use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Tests\Integration\Sessions\DatabaseSessionRegistryTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('sqlite')]
#[Group('integration')]
final class DatabaseSessionRegistryTest extends DatabaseSessionRegistryTestCase
{
    protected function createConnection(): DatabaseConnection
    {
        return new DatabaseConnection(new SqliteConfig(database: ':memory:'));
    }
}
