<?php

declare(strict_types=1);

/**
 * The connections table for a test, made by the very migration `oauth:migration` writes into a
 * project: written through MigrationWriter, loaded, and run up or down on the test's database.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Support;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Migration\Migration;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Store\ConnectionsMigration;

final readonly class ConnectionsTable
{
    private Migration $migration;

    public function __construct(
        private DatabaseConnection $connection,
        OAuth2ClientConfig $config,
    ) {
        $this->migration = WrittenMigrations::load(ConnectionsMigration::NAME, ConnectionsMigration::source($config));
    }

    public function create(): void
    {
        $this->migration->up($this->connection->schema());
    }

    public function drop(): void
    {
        $this->migration->down($this->connection->schema());
    }
}
