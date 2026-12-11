<?php

declare(strict_types=1);

/**
 * Runs the TypeScript tests via `bun test`, resolving imports through the home tsconfig the asset build
 * uses, so a test finds its packages in resources/.bun/node_modules exactly as the bundle does.
 *
 * Runs from the directory the command was started in, so paths are the project's. Flags for bun test must
 * follow `--` so the console does not parse them, e.g. `dot bun:test resources/plugins -- --bail`.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Bun\Command;

use PHPdot\Bun\Bun;
use PHPdot\Bun\Resources\AssetPipeline;
use PHPdot\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'bun:test',
    description: 'Run the TypeScript tests (bun test), resolving imports as the asset build does.',
)]
final class TestCommand extends Command
{
    /**
     * Inject the Bun service and the pipeline that owns the home tsconfig.
     *
     * @param Bun $bun
     * @param AssetPipeline $pipeline
     */
    public function __construct(
        private readonly Bun $bun,
        private readonly AssetPipeline $pipeline,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('args', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Paths and flags forwarded to bun test (put flags after --)')
            ->setHelp('Pass flags to bun test after a "--" separator, e.g. <info>bun:test resources/plugins -- --filter sort</info>.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /**
         * @var list<string> $args
         */
        $args = $input->getArgument('args');
        $cwd = getcwd();

        if ($cwd === false) {
            $output->writeln('<error>The current directory cannot be read; run bun:test from the project.</error>');

            return self::FAILURE;
        }

        return $this->bun->test($args, $this->pipeline->tsconfig(), $cwd);
    }
}
