<?php

declare(strict_types=1);

/**
 * Runs the refresher: one pass, or until stopped with --watch.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Cli;

use PHPdot\Console\Command;
use PHPdot\OAuth2\Client\Access\Refresher;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'oauth:refresh',
    description: 'Renew the access tokens that are about to run out: one pass, or with --watch until stopped. Several may run at once.',
)]
final class RefreshCommand extends Command
{
    public function __construct(
        private readonly Refresher $refresher,
        private readonly OAuth2ClientConfig $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('watch', null, InputOption::VALUE_NONE, 'Keep making passes until stopped');
        $this->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Milliseconds between passes', (string) $this->config->intervalMs);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $given = $input->getOption('interval');
        $interval = is_string($given) && ctype_digit($given) && (int) $given > 0 ? (int) $given : null;

        if ($interval === null) {
            $this->error($output, '--interval is a positive number of milliseconds.');

            return self::FAILURE;
        }

        $once = $input->getOption('watch') !== true;

        do {
            try {
                $renewed = $this->refresher->pass(time());
            } catch (Throwable $failure) {
                $this->error($output, sprintf('pass failed: %s', $failure::class));

                if ($once) {
                    return self::FAILURE;
                }

                $renewed = 0;
            }

            if ($once) {
                $this->success($output, sprintf('Renewed %d.', $renewed));
            } else {
                if ($renewed > 0 && $output->isVerbose()) {
                    $this->comment($output, sprintf('renewed %d', $renewed));
                }

                usleep($interval * 1000);
            }
        } while (!$once);

        return self::SUCCESS;
    }
}
