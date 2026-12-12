<?php

declare(strict_types=1);

/**
 * iam's tables for a test, made by the very migration `iam:migration` writes into a project: written
 * through MigrationWriter, loaded, and run up or down on the test's database.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Migration\Migration;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Storage\IamMigration;

final readonly class IamTables
{
    private Migration $migration;

    public function __construct(
        private DatabaseConnection $connection,
        IamConfig $config,
    ) {
        $this->migration = WrittenMigrations::load(IamMigration::NAME, IamMigration::source($config));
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
