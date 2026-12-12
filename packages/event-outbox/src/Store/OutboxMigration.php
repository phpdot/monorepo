<?php

declare(strict_types=1);

/**
 * The migration that creates the publications table, as the text of a file the project keeps. The
 * package never runs it: `events:migration` writes it into the project, which runs it with its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Store;

use PHPdot\EventOutbox\Config\EventOutboxConfig;

final class OutboxMigration
{
    /**
     * The migration's name after its date; a migration of this name in the project is this one.
     */
    public const string NAME = 'events_wait_in_an_outbox';

    private const string SOURCE = <<<'PHP'
        <?php

        declare(strict_types=1);

        /**
         * The table phpdot/event-outbox keeps its publications in, written by `php dot events:migration`. The file is
         * the project's: add the schema, roles, grants and row level security here, and keep `table` naming this table.
         */

        use PHPdot\Database\Migration\Migration;
        use PHPdot\Database\Schema\Blueprint;
        use PHPdot\Database\Schema\SchemaBuilder;

        return new class extends Migration {
            public function up(SchemaBuilder $schema): void
            {
                /**
                 * An event and listener are delivered once. The relay reads by due time and priority,
                 * reclaims by lease, and prune reads what completed.
                 */
                $schema->create('{table}', static function (Blueprint $table): void {
                    $table->string('id', 32)->primary();
                    $table->string('event_id', 64);
                    $table->string('event_type', 255);
                    $table->string('listener', 255);
                    $table->longText('payload');
                    $table->string('status', 16);
                    $table->integer('attempts')->default(0);
                    $table->integer('priority')->default(0);
                    $table->string('available_at', 32);
                    $table->string('lease_until', 32)->nullable();
                    $table->text('last_error')->nullable();
                    $table->string('created_at', 32);
                    $table->string('completed_at', 32)->nullable();
                    $table->unique(['event_id', 'listener'], '{bare}_event_listener_unique');
                    $table->index(['status', 'available_at', 'priority'], '{bare}_due_idx');
                    $table->index(['status', 'lease_until'], '{bare}_lease_idx');
                    $table->index(['status', 'completed_at'], '{bare}_completed_idx');
                });
            }

            public function down(SchemaBuilder $schema): void
            {
                $schema->dropIfExists('{table}');
            }
        };

        PHP;

    /**
     * The file's text, with the table name the configuration gives.
     */
    public static function source(EventOutboxConfig $config): string
    {
        $dot = strrpos($config->table, '.');

        return strtr(self::SOURCE, [
            '{table}' => $config->table,
            '{bare}' => $dot === false ? $config->table : substr($config->table, $dot + 1),
        ]);
    }
}
