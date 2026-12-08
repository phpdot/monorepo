<?php

declare(strict_types=1);

/**
 * events:install — create the publications table and its indexes.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Cli;

use PHPdot\Console\Command;
use PHPdot\EventOutbox\Store\OutboxSchema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'events:install',
    description: 'Create the event publications table and its indexes.',
)]
final class InstallCommand extends Command
{
    public function __construct(
        private readonly OutboxSchema $schema,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->schema->install();
        $this->success($output, 'Event publications table installed.');

        return self::SUCCESS;
    }
}
