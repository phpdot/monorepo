<?php

declare(strict_types=1);

/**
 * The scheduler's tables for a test, made by the very migration `scheduler:migration` writes into a
 * project: written through MigrationWriter, loaded, and run up or down on the test's database.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Tests\Support;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Migration\Migration;
use PHPdot\Scheduler\Config\SchedulerConfig;
use PHPdot\Scheduler\Store\SchedulerMigration;

final readonly class SchedulerTables
{
    private Migration $migration;

    public function __construct(
        private DatabaseConnection $connection,
        SchedulerConfig $config,
    ) {
        $this->migration = WrittenMigrations::load(SchedulerMigration::NAME, SchedulerMigration::source($config));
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
