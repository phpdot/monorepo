<?php

declare(strict_types=1);

/**
 * events:monitor — how many publications stand at each status, and whether any need a person. Schedulable, every
 * five minutes by default, so a failed or stuck publication turns into a failed scheduled run.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Cli;

use PHPdot\Console\Command;
use PHPdot\Contracts\Event\PublicationStatus;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Scheduler\Attribute\Scheduled;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'events:monitor',
    description: 'Count event publications by status. Exits 1 when any failed or is stuck.',
)]
#[Scheduled(name: 'events.monitor', pattern: '*/5 * * * *')]
final class MonitorCommand extends Command
{
    private const int STUCK_SAMPLE = 1000;

    public function __construct(
        private readonly PublicationStoreInterface $store,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $counts = $this->store->counts();
        $stuck = count($this->store->stuck(self::STUCK_SAMPLE));
        $rows = [];

        foreach (PublicationStatus::cases() as $status) {
            $rows[] = ['Status' => $status->value, 'Publications' => (string) ($counts[$status->value] ?? 0)];
        }

        $rows[] = ['Status' => 'stuck (lease ran out)', 'Publications' => $stuck === self::STUCK_SAMPLE ? self::STUCK_SAMPLE . '+' : (string) $stuck];

        $this->table($output, $rows);

        return ($counts[PublicationStatus::FAILED->value] ?? 0) > 0 || $stuck > 0 ? self::FAILURE : self::SUCCESS;
    }
}
