<?php

declare(strict_types=1);

/**
 * The publications table for a test, made by the very migration `events:migration` writes into a
 * project: written through MigrationWriter, loaded, and run up or down on the test's database.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Support;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Migration\Migration;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\Store\OutboxMigration;

final readonly class OutboxTable
{
    private Migration $migration;

    public function __construct(
        private DatabaseConnection $connection,
        EventOutboxConfig $config,
    ) {
        $this->migration = WrittenMigrations::load(OutboxMigration::NAME, OutboxMigration::source($config));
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
