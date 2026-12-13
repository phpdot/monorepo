<?php

declare(strict_types=1);

/**
 * iam's tables for a test, made by the very migrations `iam:migration` writes into a project: written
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
    /**
     * @var list<Migration>
     */
    private array $migrations;

    public function __construct(
        private DatabaseConnection $connection,
        IamConfig $config,
    ) {
        $migrations = [];

        foreach (IamMigration::all($config) as $name => $source) {
            $migrations[] = WrittenMigrations::load($name, $source);
        }

        $this->migrations = $migrations;
    }

    public function create(): void
    {
        foreach ($this->migrations as $migration) {
            $migration->up($this->connection->schema());
        }
    }

    public function drop(): void
    {
        foreach (array_reverse($this->migrations) as $migration) {
            $migration->down($this->connection->schema());
        }
    }
}
