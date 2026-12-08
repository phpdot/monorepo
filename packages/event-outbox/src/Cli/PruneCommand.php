<?php

declare(strict_types=1);

/**
 * events:prune — delete publications that completed long enough ago.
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
    name: 'events:prune',
    description: 'Delete completed event publications older than a number of days.',
)]
final class PruneCommand extends Command
{
    use ReadsNumbers;

    public function __construct(
        private readonly PublicationStoreInterface $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Keep completed publications this many days', '30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $this->number($input, $output, 'days', 0);

        if ($days === null) {
            return self::FAILURE;
        }

        $this->success($output, sprintf('Pruned %d completed (%d-day retention).', $this->store->prune($days * 86400), $days));

        return self::SUCCESS;
    }
}
