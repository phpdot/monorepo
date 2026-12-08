<?php

declare(strict_types=1);

/**
 * The sign-in code store on PostgreSql.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration\SignInCode\PostgreSql;

use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Tests\Integration\SignInCode\SignInCodeStoreTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('pgsql')]
#[Group('integration')]
final class SignInCodeStoreTest extends SignInCodeStoreTestCase
{
    protected function createConnection(): DatabaseConnection
    {
        return new DatabaseConnection(new PostgresConfig(database: $this->setting('PG_DB', 'phpdot_test'), host: $this->setting('PG_HOST', '127.0.0.1'), port: (int) $this->setting('PG_PORT', '5432'), username: $this->setting('PG_USER', 'postgres'), password: $this->setting('PG_PASS', 'postgres')));
    }
}
