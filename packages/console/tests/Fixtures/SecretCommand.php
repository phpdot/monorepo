<?php

declare(strict_types=1);

namespace PHPdot\Console\Tests\Fixtures;

use PHPdot\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A hidden command: runnable, never listed.
 */
#[AsCommand(name: 'secret:run', description: 'Not listed', hidden: true)]
final class SecretCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('secret ran');

        return self::SUCCESS;
    }
}
