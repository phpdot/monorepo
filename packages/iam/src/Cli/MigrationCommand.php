<?php

declare(strict_types=1);

/**
 * Writes the migrations iam's tables need into the project's database/migrations, each once: a project
 * that has the first is given only the later ones. iam never touches the database: the project edits the
 * files and runs them with its own migrations.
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
    description: "Write the migrations iam's tables need into the project's database/migrations, each once.",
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
        foreach (IamMigration::all($this->config) as $name => $source) {
            $written = $this->writer->write($name, $source);

            if ($written->fresh) {
                $this->success($output, "Written: {$written->file}. Edit it freely, then run database:migrate.");
            } else {
                $this->info($output, "Already there: {$written->file}. Nothing written.");
            }
        }

        return self::SUCCESS;
    }
}
