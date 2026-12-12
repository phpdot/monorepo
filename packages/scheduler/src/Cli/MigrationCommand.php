<?php

declare(strict_types=1);

/**
 * Writes the migration that creates the scheduler's tables into the project's database/migrations,
 * once. The package never touches the database: the project edits the file and runs it with its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Cli;

use PHPdot\Console\Command;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\Scheduler\Config\SchedulerConfig;
use PHPdot\Scheduler\Store\SchedulerMigration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'scheduler:migration',
    description: "Write the migration that creates the scheduler's tables into the project's database/migrations.",
)]
final class MigrationCommand extends Command
{
    protected bool $coroutine = false;

    public function __construct(
        private readonly MigrationWriter $writer,
        private readonly SchedulerConfig $config,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $written = $this->writer->write(SchedulerMigration::NAME, SchedulerMigration::source($this->config));

        if ($written->fresh) {
            $this->success($output, "Written: {$written->file}. Edit it freely, then run database:migrate.");
        } else {
            $this->info($output, "Already there: {$written->file}. Nothing written.");
        }

        return self::SUCCESS;
    }
}
