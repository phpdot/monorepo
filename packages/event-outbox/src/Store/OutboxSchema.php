<?php

declare(strict_types=1);

/**
 * Creates the publications table and its indexes. Installing again changes nothing that is
 * already there and adds what is missing.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Store;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Schema\Blueprint;
use PHPdot\EventOutbox\Config\EventOutboxConfig;

final readonly class OutboxSchema
{
    private Dialect $dialect;

    public function __construct(
        private DatabaseConnection $connection,
        private EventOutboxConfig $config = new EventOutboxConfig(),
    ) {
        $this->dialect = new Dialect($connection->getDriverName());
    }

    /**
     * Create the table when it is missing, then any index that is missing.
     *
     * @return void
     */
    public function install(): void
    {
        $schema = $this->connection->schema();
        $table = $this->config->table;
        $indexes = $this->indexes();

        if (!$schema->hasTable($table)) {
            $schema->create($table, static function (Blueprint $blueprint) use ($indexes): void {
                $blueprint->string('id', 32)->primary();
                $blueprint->string('event_id', 64);
                $blueprint->string('event_type', 255);
                $blueprint->string('listener', 255);
                $blueprint->longText('payload');
                $blueprint->string('status', 16);
                $blueprint->integer('attempts')->default(0);
                $blueprint->integer('priority')->default(0);
                $blueprint->string('available_at', 32);
                $blueprint->string('lease_until', 32)->nullable();
                $blueprint->text('last_error')->nullable();
                $blueprint->string('created_at', 32);
                $blueprint->string('completed_at', 32)->nullable();
                $blueprint->unique(['event_id', 'listener'], array_key_first($indexes));

                foreach (array_slice($indexes, 1, null, true) as $name => $columns) {
                    $blueprint->index($columns, $name);
                }
            });

            return;
        }

        foreach (array_slice($indexes, 1, null, true) as $name => $columns) {
            if ($this->connection->selectOne($this->dialect->indexLookup(), [$this->bareTable(), $name]) === null) {
                $schema->table($table, static function (Blueprint $blueprint) use ($columns, $name): void {
                    $blueprint->index($columns, $name);
                });
            }
        }
    }

    /**
     * Whether the table exists.
     *
     * @return bool
     */
    public function installed(): bool
    {
        return $this->connection->schema()->hasTable($this->config->table);
    }

    /**
     * Drop the table.
     *
     * @return void
     */
    public function drop(): void
    {
        $this->connection->schema()->dropIfExists($this->config->table);
    }

    /**
     * The unique index first, then the plain ones, by name.
     *
     * @return non-empty-array<string, list<string>>
     */
    private function indexes(): array
    {
        $prefix = $this->bareTable();

        return [
            "{$prefix}_event_listener_unique" => ['event_id', 'listener'],
            "{$prefix}_due_idx" => ['status', 'available_at', 'priority'],
            "{$prefix}_lease_idx" => ['status', 'lease_until'],
            "{$prefix}_completed_idx" => ['status', 'completed_at'],
        ];
    }

    private function bareTable(): string
    {
        $dot = strrpos($this->config->table, '.');

        return $dot === false ? $this->config->table : substr($this->config->table, $dot + 1);
    }
}
