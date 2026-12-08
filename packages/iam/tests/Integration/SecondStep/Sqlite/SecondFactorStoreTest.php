<?php

declare(strict_types=1);

/**
 * The second-factor store on Sqlite.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\SecondStep\Sqlite;

use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Tests\Integration\SecondStep\SecondFactorStoreTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('sqlite')]
#[Group('integration')]
final class SecondFactorStoreTest extends SecondFactorStoreTestCase
{
    protected function createConnection(): DatabaseConnection
    {
        return new DatabaseConnection(new SqliteConfig(database: ':memory:'));
    }
}
