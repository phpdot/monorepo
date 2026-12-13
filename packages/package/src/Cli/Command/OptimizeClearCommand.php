<?php

declare(strict_types=1);

/**
 * `php dot optimize:clear`: removes what `optimize` kept, so every discovery scans again at the next boot.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Cli\Command;

use PHPdot\Package\PackageManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'optimize:clear', description: 'Remove what optimize kept, so every discovery scans again.')]
final class OptimizeClearCommand extends Command
{
    /**
     * @param PackageManager $manager Holds what optimize kept
     */
    public function __construct(private readonly PackageManager $manager)
    {
        parent::__construct();
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     *
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->manager->clearCache();
        $output->writeln('  <info>cleared</info> ' . $this->manager->cachePath());

        return Command::SUCCESS;
    }
}
