<?php

declare(strict_types=1);

/**
 * The outbox's upkeep is schedulable as shipped: events:prune daily at a quiet hour keeping the configured days,
 * events:monitor every five minutes; a project moves either by its config or its stored schedule, never in code.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Unit\Cli;

use PHPdot\EventOutbox\Cli\MonitorCommand;
use PHPdot\EventOutbox\Cli\PruneCommand;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\Exception\InvalidConfigurationException;
use PHPdot\EventOutbox\Store\InMemoryPublicationStore;
use PHPdot\Scheduler\Attribute\Scheduled;
use PHPdot\Scheduler\Schedule\Pattern;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Console\Tester\CommandTester;

final class UpkeepTest extends TestCase
{
    #[Test]
    public function bothCommandsCarryTheirDefaultTiming(): void
    {
        $timings = [];

        foreach ([PruneCommand::class, MonitorCommand::class] as $command) {
            foreach (new ReflectionClass($command)->getAttributes(Scheduled::class) as $attribute) {
                $scheduled = $attribute->newInstance();
                self::assertNotNull($scheduled->pattern);
                Pattern::cron($scheduled->pattern);
                $timings[$scheduled->name] = [$scheduled->pattern, $scheduled->args];
            }
        }

        self::assertSame([
            'events.prune' => ['57 3 * * *', null],
            'events.monitor' => ['*/5 * * * *', null],
        ], $timings, 'the prune passes no --days, so the configured days rule');
    }

    #[Test]
    public function thePruneKeepsTheConfiguredDaysUnlessTold(): void
    {
        $config = new EventOutboxConfig(pruneDays: 7);
        $prune = new CommandTester(new PruneCommand(new InMemoryPublicationStore($config), $config));

        self::assertSame(PruneCommand::SUCCESS, $prune->execute([]));
        self::assertStringContainsString('(7-day retention)', $prune->getDisplay());

        self::assertSame(PruneCommand::SUCCESS, $prune->execute(['--days' => '2']));
        self::assertStringContainsString('(2-day retention)', $prune->getDisplay());
    }

    #[Test]
    public function thirtyDaysAreKeptByDefault(): void
    {
        self::assertSame(30, new EventOutboxConfig()->pruneDays);
    }

    #[Test]
    public function aNegativeRetentionIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new EventOutboxConfig(pruneDays: -1);
    }
}
