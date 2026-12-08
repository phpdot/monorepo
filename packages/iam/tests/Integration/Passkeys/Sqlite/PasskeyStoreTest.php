<?php

declare(strict_types=1);

/**
 * The passkey store on Sqlite.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\Passkeys\Sqlite;

use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Tests\Integration\Passkeys\PasskeyStoreTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('sqlite')]
#[Group('integration')]
final class PasskeyStoreTest extends PasskeyStoreTestCase
{
    protected function createConnection(): DatabaseConnection
    {
        return new DatabaseConnection(new SqliteConfig(database: ':memory:'));
    }
}
