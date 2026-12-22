<?php

declare(strict_types=1);

namespace PHPdot\Scheduler\Tests\Support;

use PHPdot\Console\Command;
use PHPdot\Scheduler\Attribute\Scheduled;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'demo:timed', description: 'A schedulable command with a default timing')]
#[Scheduled(name: 'demo.timed', pattern: '17 3 * * *', args: '--days=30')]
final class TimedSeededCommand extends Command
{
    protected bool $coroutine = false;

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return self::SUCCESS;
    }
}
