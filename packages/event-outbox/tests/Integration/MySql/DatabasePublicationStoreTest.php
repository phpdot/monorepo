<?php

declare(strict_types=1);

/**
 * The database store on MySQL.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Integration\MySql;

use PHPdot\Database\Connection\MySql\MySqlConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\EventOutbox\Tests\Integration\DatabasePublicationStoreTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('mysql')]
#[Group('integration')]
final class DatabasePublicationStoreTest extends DatabasePublicationStoreTestCase
{
    protected function createConnection(): DatabaseConnection
    {
        return new DatabaseConnection(new MySqlConfig(
            host: $this->setting('MYSQL_HOST', '127.0.0.1'),
            port: (int) $this->setting('MYSQL_PORT', '3306'),
            database: $this->setting('MYSQL_DB', 'phpdot_test'),
            username: $this->setting('MYSQL_USER', 'root'),
            password: $this->setting('MYSQL_PASS', 'root'),
        ));
    }
}
