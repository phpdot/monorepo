<?php

declare(strict_types=1);

/**
 * The drain as a process, in commit order, each line saying what became of a message or of a row:
 * in batches of what had already arrived when the source can hand them over (each row's changes
 * folded into one), otherwise one message at a time. It ends only when the source ends the stream,
 * which is a failure.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Cli;

use DateTimeImmutable;
use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Cdc\Drain;
use PHPdot\Console\Command;
use PHPdot\Contracts\Cdc\ChangeBatchSourceInterface;
use PHPdot\Contracts\Cdc\ChangeSourceInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'cdc:drain',
    description: 'Consume every followed row change and hand each to the listeners of its table.',
)]
final class DrainCommand extends Command
{
    /**
     * @param ChangeSourceInterface $source The stream of committed changes
     * @param Drain $drain Tells each change to the listeners of its table
     * @param CdcConfig $config Names the folders the listeners live in
     */
    public function __construct(
        private readonly ChangeSourceInterface $source,
        private readonly Drain $drain,
        private readonly CdcConfig $config,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->config->paths === []) {
            $this->error($output, 'cdc.paths names no folder: no listener would be found and every change would be taken and lost. Name the folders in config/cdc.php.');

            return self::FAILURE;
        }

        $output->writeln('Draining — each change is told to the listeners of its table.');

        if ($this->source instanceof ChangeBatchSourceInterface) {
            $this->source->consumeBatches(function (array $bodies) use ($output): void {
                $at = new DateTimeImmutable()->format('H:i:s');

                foreach ($this->drain->takeAll(array_values(array_filter($bodies, is_string(...)))) as $line) {
                    $output->writeln($at . '  ' . $line);
                }
            }, $this->config->batch);
        } else {
            $this->source->consume(function (string $body) use ($output): void {
                $output->writeln(new DateTimeImmutable()->format('H:i:s') . '  ' . $this->drain->take($body));
            });
        }

        $this->error($output, 'The source ended the stream.');

        return self::FAILURE;
    }
}
