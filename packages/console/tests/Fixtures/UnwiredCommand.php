<?php

declare(strict_types=1);

namespace PHPdot\Console\Tests\Fixtures;

use PHPdot\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A command whose dependency nothing binds, with aliases and hidden, as packages declare them.
 */
#[AsCommand(name: 'unwired:run', description: 'Needs what nobody bound', aliases: ['unwired'])]
final class UnwiredCommand extends Command
{
    public function __construct(
        private readonly UnboundDependency $dependency,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln($this->dependency->answer());

        return self::SUCCESS;
    }
}
