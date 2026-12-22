<?php

declare(strict_types=1);

/**
 * Writes the migration that creates the translation tables into the project's database/migrations, once, seeded with
 * the project's default language. The package never touches the database: the project edits the file and runs it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Cli;

use PHPdot\Console\Command;
use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Store\TranslatableMigration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'translatable:migration',
    description: "Write the migration that creates the translation tables into the project's database/migrations.",
)]
final class MigrationCommand extends Command
{
    protected bool $coroutine = false;

    public function __construct(
        private readonly MigrationWriter $writer,
        private readonly TranslatableConfig $config,
        private readonly ConfigurationInterface $configuration,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('language', null, InputOption::VALUE_REQUIRED, "The language the table starts with, enabled and the default; config/i18n.php's default when left out, else en");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $given = $input->getOption('language');
        $language = is_string($given) && $given !== '' ? $given : $this->configuration->string('i18n.default', 'en');
        $written = $this->writer->write(TranslatableMigration::NAME, TranslatableMigration::source($this->config, $language));

        if ($written->fresh) {
            $this->success($output, "Written: {$written->file}, starting with '{$language}'. Edit it freely, then run database:migrate.");
        } else {
            $this->info($output, "Already there: {$written->file}. Nothing written.");
        }

        return self::SUCCESS;
    }
}
