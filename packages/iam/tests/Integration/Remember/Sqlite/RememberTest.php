<?php

declare(strict_types=1);

/**
 * Remember-me and known devices on Sqlite.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\Remember\Sqlite;

use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Tests\Integration\Remember\RememberTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('sqlite')]
#[Group('integration')]
final class RememberTest extends RememberTestCase
{
    protected function createConnection(): DatabaseConnection
    {
        return new DatabaseConnection(new SqliteConfig(database: ':memory:'));
    }
}
