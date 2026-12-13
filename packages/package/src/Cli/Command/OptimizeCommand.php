<?php

declare(strict_types=1);

/**
 * `php dot optimize`: runs every installed package's discovery once and keeps each result, so the next boot reads
 * them instead of scanning. What was kept before is cleared first, so a discovery never reads its own old result.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Cli\Command;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Package\PackageManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'optimize', description: "Keep every package's discovery result, so the next boot does not scan.")]
final class OptimizeCommand extends Command
{
    /**
     * @param PackageManager $manager Finds the discoveries and keeps their results
     * @param ConfigurationInterface $config The project's configuration, which tells each discovery where to look
     */
    public function __construct(
        private readonly PackageManager $manager,
        private readonly ConfigurationInterface $config,
    ) {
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
        $manifest = $this->manager->loadedManifest();

        foreach ($this->manager->discoveries() as $discovery) {
            $this->manager->cache($discovery->name(), $discovery->discover($this->config, $manifest));
            $output->writeln("  <info>kept</info> {$discovery->name()}");
        }

        return Command::SUCCESS;
    }
}
