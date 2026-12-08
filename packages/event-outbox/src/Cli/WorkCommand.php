<?php

declare(strict_types=1);

/**
 * events:work — run the listeners of the publications the transport delivers.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Cli;

use PHPdot\Console\Command;
use PHPdot\Contracts\Event\PublicationTransportInterface;
use PHPdot\EventOutbox\Worker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'events:work',
    description: 'Run background listeners as their publications are delivered. Runs until stopped.',
)]
final class WorkCommand extends Command
{
    public function __construct(
        private readonly PublicationTransportInterface $transport,
        private readonly Worker $worker,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->comment($output, 'working');

        $this->transport->consume(function (string $id) use ($output): void {
            $outcome = $this->worker->handle($id);

            if ($output->isVerbose()) {
                $this->comment($output, sprintf('%s %s', $id, $outcome->value));
            }
        });

        return self::SUCCESS;
    }
}
