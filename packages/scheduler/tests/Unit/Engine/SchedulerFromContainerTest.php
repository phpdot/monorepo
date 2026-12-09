<?php

declare(strict_types=1);

/**
 * The scheduler as an application gets it: built by a container, with the tracer the container
 * binds. A hand-built scheduler proves nothing about that.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Tests\Unit\Engine;

use DateTimeImmutable;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Scheduler\Cli\TickCommand;
use PHPdot\Scheduler\Contract\SchedulerStoreInterface;
use PHPdot\Scheduler\Engine\Scheduler;
use PHPdot\Scheduler\Schedule\Pattern;
use PHPdot\Scheduler\Schedule\ScheduleDefinition;
use PHPdot\Scheduler\Tests\Support\FakeStore;
use PHPdot\Scheduler\Tests\Support\RecordingTracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

final class SchedulerFromContainerTest extends TestCase
{
    #[Test]
    public function theContainerGivesTheSchedulerTheBoundTracerAndItsLinesReachIt(): void
    {
        $store = new FakeStore();
        $store->saveDefinition(new ScheduleDefinition(id: 'every-minute', command: 'dot reports:generate', pattern: Pattern::every('60s')));
        $store->failingSchedules = ['every-minute'];
        $tracer = new RecordingTracer();

        $container = new ContainerBuilder()
            ->addDefinitions([SchedulerStoreInterface::class => $store, TracerInterface::class => $tracer])
            ->build();

        $engine = $container->get(Scheduler::class);
        self::assertInstanceOf(Scheduler::class, $engine);
        self::assertInstanceOf(TickCommand::class, $container->get(TickCommand::class));

        $engine->tick(new DateTimeImmutable('2026-09-05T12:34:10+00:00'));

        self::assertSame([['queue', 'error', 'schedule.store_failed']], array_map(static fn(array $log): array => [$log['channel'], $log['level'], $log['message']], $tracer->logs));
    }

    #[Test]
    public function withNoTracerBoundTheContainerCannotBuildTheScheduler(): void
    {
        $container = new ContainerBuilder()
            ->addDefinitions([SchedulerStoreInterface::class => new FakeStore()])
            ->build();

        $this->expectException(Throwable::class);

        $container->get(Scheduler::class);
    }
}
