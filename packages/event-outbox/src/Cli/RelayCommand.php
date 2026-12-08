<?php

declare(strict_types=1);

/**
 * events:relay — hand the publications that are due to the workers, pass after pass.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Cli;

use PHPdot\Console\Command;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\Contract\RelayInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'events:relay',
    description: 'Relay due event publications to the workers. Runs until stopped; killing it loses nothing.',
)]
final class RelayCommand extends Command
{
    use ReadsNumbers;

    public function __construct(
        private readonly RelayInterface $relay,
        private readonly EventOutboxConfig $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Make one pass and exit');
        $this->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Milliseconds between passes', (string) $this->config->relayIntervalMs);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $interval = $this->number($input, $output, 'interval');

        if ($interval === null) {
            return self::FAILURE;
        }

        $once = $input->getOption('once') === true;

        if (!$once) {
            $this->comment($output, sprintf('relaying — every %dms', $interval));
        }

        do {
            try {
                $sent = $this->relay->relay();
            } catch (Throwable $failure) {
                $this->error($output, sprintf('pass failed: %s', $failure->getMessage()));

                if ($once) {
                    return self::FAILURE;
                }

                $sent = 0;
            }

            if ($once) {
                $this->success($output, sprintf('Relayed %d.', $sent));
            } else {
                if ($sent > 0 && $output->isVerbose()) {
                    $this->comment($output, sprintf('relayed %d', $sent));
                }

                usleep($interval * 1000);
            }
        } while (!$once);

        return self::SUCCESS;
    }
}
