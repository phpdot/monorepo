<?php

declare(strict_types=1);

/**
 * events:prune — delete publications that completed long enough ago: the configured days, unless --days names
 * others. Schedulable, daily at a quiet hour by default; the stored schedule then owns when it runs.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Cli;

use PHPdot\Console\Command;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\Scheduler\Attribute\Scheduled;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'events:prune',
    description: 'Delete completed event publications older than a number of days.',
)]
#[Scheduled(name: 'events.prune', pattern: '57 3 * * *')]
final class PruneCommand extends Command
{
    use ReadsNumbers;

    public function __construct(
        private readonly PublicationStoreInterface $store,
        private readonly EventOutboxConfig $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Keep completed publications this many days; the configured pruneDays when not given');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getOption('days') === null ? $this->config->pruneDays : $this->number($input, $output, 'days', 0);

        if ($days === null) {
            return self::FAILURE;
        }

        $this->success($output, sprintf('Pruned %d completed (%d-day retention).', $this->store->prune($days * 86400), $days));

        return self::SUCCESS;
    }
}
