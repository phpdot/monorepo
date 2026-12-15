<?php

declare(strict_types=1);

/**
 * scheduler:trigger — fire one schedule now, bypassing its pattern but not
 * the claim: a live run or a full host still refuses the fire.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Cli;

use PHPdot\Console\Command;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Scheduler\Config\SchedulerConfig;
use PHPdot\Scheduler\Contract\SchedulerAdminStoreInterface;
use PHPdot\Scheduler\Contract\TaskRunnerInterface;
use PHPdot\Scheduler\Engine\Scheduler;
use PHPdot\Scheduler\Engine\TickResult;
use PHPdot\Scheduler\Runner\ProcessRunner;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'scheduler:trigger',
    description: 'Run one schedule now, claim-guarded like any fire.',
)]
final class TriggerCommand extends Command
{
    use ReadsSchedulerInput;

    protected bool $coroutine = false;

    private readonly Scheduler $engine;

    /**
     * The engine runs on the admin store: a fire typed at a terminal is the
     * operator's, not the worker's.
     *
     * @param SchedulerAdminStoreInterface $store Where definitions and runs live
     * @param TracerInterface $tracer Where the fire is logged
     * @param TaskRunnerInterface $runner What runs the command
     * @param SchedulerConfig $config The scheduler's settings
     * @param ClockInterface $clock The time the fire is taken at
     */
    public function __construct(
        SchedulerAdminStoreInterface $store,
        TracerInterface $tracer,
        TaskRunnerInterface $runner = new ProcessRunner(),
        SchedulerConfig $config = new SchedulerConfig(),
        ClockInterface $clock = new NativeClock(),
    ) {
        $this->engine = new Scheduler($store, $tracer, $runner, $config, $clock);
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'The schedule id');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $this->stringArgument($input, 'id');
        $outcome = $this->engine->trigger($id);

        if ($outcome === null) {
            $this->error($output, sprintf('No schedule "%s".', $id));

            return self::FAILURE;
        }

        $this->table($output, [[
            'schedule' => $outcome->scheduleId,
            'tick' => $outcome->tick ?? '—',
            'result' => $outcome->result->value,
            'ms' => $outcome->durationMs === null ? '—' : (string) $outcome->durationMs,
            'detail' => $outcome->detail ?? '',
        ]]);

        return $outcome->result === TickResult::SUCCEEDED ? self::SUCCESS : self::FAILURE;
    }
}
