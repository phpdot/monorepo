<?php

declare(strict_types=1);

/**
 * The migration that creates the scheduler's tables, as the text of a file the project keeps. The
 * package never runs it: `scheduler:migration` writes it into the project, which runs it with its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Store;

use PHPdot\Scheduler\Config\SchedulerConfig;

final class SchedulerMigration
{
    /**
     * The migration's name after its date; a migration of this name in the project is this one.
     */
    public const string NAME = 'the_scheduler_keeps_its_schedules_and_runs';

    private const string SOURCE = <<<'PHP'
        <?php

        declare(strict_types=1);

        /**
         * The tables phpdot/scheduler keeps schedules, runs and its catalog in, written by `php dot scheduler:migration`.
         * The file is the project's: add the schema, roles, grants and row level security; SchedulerConfig names these tables.
         */

        use PHPdot\Database\Migration\Migration;
        use PHPdot\Database\Schema\Blueprint;
        use PHPdot\Database\Schema\SchemaBuilder;

        return new class extends Migration {
            public function up(SchemaBuilder $schema): void
            {
                /**
                 * A schedule. Its command runs as a shell command on every server that ticks, so write
                 * access to this table is code execution: grant it with the care of deploy credentials.
                 */
                $schema->create('{schedules}', static function (Blueprint $table): void {
                    $table->string('id', 64)->primary();
                    $table->text('command');
                    $table->string('pattern', 64);
                    $table->string('timezone', 64)->default('UTC');
                    $table->integer('timeout_seconds')->default(300);
                    $table->integer('idle_timeout_seconds')->nullable();
                    $table->string('overlap', 16)->default('forbid');
                    $table->integer('grace_seconds')->default(90);
                    $table->boolean('enabled');
                    $table->string('description', 255)->nullable();
                    $table->string('created_at', 32)->nullable();
                    $table->string('updated_at', 32)->nullable();
                });

                /**
                 * One fire of a schedule; the unique pair makes a fire claimed once across servers. The
                 * indexes serve the claim, the lease sweep, the monitor, history and pruning.
                 */
                $schema->create('{runs}', static function (Blueprint $table): void {
                    $table->id();
                    $table->string('schedule_id', 64);
                    $table->string('tick', 32);
                    $table->string('state', 16)->default('running');
                    $table->integer('attempt')->default(1);
                    $table->text('attempts')->nullable();
                    $table->string('claimed_by', 128);
                    $table->string('server_host', 128);
                    $table->string('started_at', 32);
                    $table->string('heartbeat_at', 32)->nullable();
                    $table->string('lease_expires_at', 32);
                    $table->string('finished_at', 32)->nullable();
                    $table->integer('exit_code')->nullable();
                    $table->integer('duration_ms')->nullable();
                    $table->text('output_tail')->nullable();
                    $table->text('error')->nullable();
                    $table->unique(['schedule_id', 'tick'], '{runs:bare}_schedule_tick_unique');
                    $table->index(['schedule_id'], '{runs:bare}_schedule_idx');
                    $table->index(['server_host', 'state', 'lease_expires_at'], '{runs:bare}_host_state_lease_idx');
                    $table->index(['schedule_id', 'state', 'started_at'], '{runs:bare}_schedule_state_started_idx');
                    $table->index(['state', 'lease_expires_at'], '{runs:bare}_state_lease_idx');
                    $table->index(['started_at', 'id'], '{runs:bare}_started_idx');
                });

                /**
                 * The commands marked #[Scheduled], as scheduler:sync last found them: what can be scheduled.
                 */
                $schema->create('{catalog}', static function (Blueprint $table): void {
                    $table->string('name', 64)->primary();
                    $table->text('command');
                    $table->string('description', 255)->nullable();
                    $table->string('updated_at', 32)->nullable();
                });
            }

            public function down(SchemaBuilder $schema): void
            {
                $schema->dropIfExists('{catalog}');
                $schema->dropIfExists('{runs}');
                $schema->dropIfExists('{schedules}');
            }
        };

        PHP;

    /**
     * The file's text, with the table names the configuration gives.
     */
    public static function source(SchedulerConfig $config): string
    {
        $names = [];

        foreach (['schedules' => $config->schedulesTable, 'runs' => $config->runsTable, 'catalog' => $config->catalogTable] as $key => $name) {
            $dot = strrpos($name, '.');
            $names['{' . $key . '}'] = $name;
            $names['{' . $key . ':bare}'] = $dot === false ? $name : substr($name, $dot + 1);
        }

        return strtr(self::SOURCE, $names);
    }
}
