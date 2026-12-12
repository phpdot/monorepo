<?php

declare(strict_types=1);

/**
 * Writes the migration that creates the connections table into the project's database/migrations,
 * once. The package never touches the database: the project edits the file and runs it with its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Cli;

use PHPdot\Console\Command;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Store\ConnectionsMigration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'oauth:migration',
    description: "Write the migration that creates the connections table into the project's database/migrations.",
)]
final class MigrationCommand extends Command
{
    public function __construct(
        private readonly MigrationWriter $writer,
        private readonly OAuth2ClientConfig $config,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $written = $this->writer->write(ConnectionsMigration::NAME, ConnectionsMigration::source($this->config));

        if ($written->fresh) {
            $this->success($output, "Written: {$written->file}. Edit it freely, then run database:migrate.");
        } else {
            $this->info($output, "Already there: {$written->file}. Nothing written.");
        }

        return self::SUCCESS;
    }
}
