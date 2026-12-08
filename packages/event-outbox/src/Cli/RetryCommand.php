<?php

declare(strict_types=1);

/**
 * events:retry — make failed publications pending again.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Cli;

use PHPdot\Console\Command;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'events:retry',
    description: 'Make a failed event publication, or all of them, pending again.',
)]
final class RetryCommand extends Command
{
    private const int BATCH = 500;

    public function __construct(
        private readonly PublicationStoreInterface $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::OPTIONAL, 'The publication to retry');
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Retry every failed publication');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getArgument('id');

        if ($input->getOption('all') === true) {
            $retried = 0;

            do {
                $batch = $this->store->failed(self::BATCH);

                foreach ($batch as $publication) {
                    $retried += $this->store->retry($publication->id) ? 1 : 0;
                }
            } while (count($batch) === self::BATCH);

            $this->success($output, sprintf('Retrying %d.', $retried));

            return self::SUCCESS;
        }

        if (!is_string($id) || $id === '') {
            $this->error($output, 'Give a publication id, or --all.');

            return self::FAILURE;
        }

        if (!$this->store->retry($id)) {
            $this->error($output, sprintf('No failed publication "%s".', $id));

            return self::FAILURE;
        }

        $this->success($output, sprintf('Retrying %s.', $id));

        return self::SUCCESS;
    }
}
