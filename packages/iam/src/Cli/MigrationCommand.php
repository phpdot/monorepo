<?php

declare(strict_types=1);

/**
 * Writes the migration that creates iam's tables into the project's database/migrations, once. iam
 * never touches the database: the project edits the file and runs it with its own migrations.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Cli;

use PHPdot\Console\Command;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Storage\IamMigration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'iam:migration',
    description: "Write the migration that creates iam's tables into the project's database/migrations.",
)]
final class MigrationCommand extends Command
{
    public function __construct(
        private readonly MigrationWriter $writer,
        private readonly IamConfig $config,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $written = $this->writer->write(IamMigration::NAME, IamMigration::source($this->config));

        if ($written->fresh) {
            $this->success($output, "Written: {$written->file}. Edit it freely, then run database:migrate.");
        } else {
            $this->info($output, "Already there: {$written->file}. Nothing written.");
        }

        return self::SUCCESS;
    }
}
