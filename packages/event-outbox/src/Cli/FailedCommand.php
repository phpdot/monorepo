<?php

declare(strict_types=1);

/**
 * events:failed — list the publications that failed for good.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Cli;

use PHPdot\Console\Command;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'events:failed',
    description: 'List the event publications that failed.',
)]
final class FailedCommand extends Command
{
    use ReadsNumbers;

    public function __construct(
        private readonly PublicationStoreInterface $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'How many to list, newest first', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = $this->number($input, $output, 'limit');

        if ($limit === null) {
            return self::FAILURE;
        }

        $failed = $this->store->failed($limit);

        if ($failed === []) {
            $this->success($output, 'No failed publications.');

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($failed as $publication) {
            $rows[] = [
                'Id' => $publication->id,
                'Event' => $publication->eventType,
                'Listener' => $publication->listener,
                'Attempts' => (string) $publication->attempts,
                'Recorded' => (string) $publication->createdAt,
                'Error' => mb_strimwidth((string) $publication->lastError, 0, 120, '…'),
            ];
        }

        $this->table($output, $rows);

        return self::SUCCESS;
    }
}
