<?php

declare(strict_types=1);

namespace PHPdot\Scheduler\Tests\Unit\Schedule;

use PHPdot\Scheduler\Schedule\Pattern;
use PHPdot\Scheduler\Schedule\PatternKind;
use PHPdot\Scheduler\Schedule\Preset;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PresetTest extends TestCase
{
    #[Test]
    public function fixedPresetsExpandToTheirExpressions(): void
    {
        self::assertSame('60s', Preset::EVERY_MINUTE->expression('any-id'));
        self::assertSame('300s', Preset::EVERY_FIVE_MINUTES->expression('any-id'));
        self::assertSame('0 * * * *', Preset::HOURLY->expression('any-id'));
    }

    #[Test]
    public function dailyMidnightStaggeringStaysInsideTheHourAndIsStable(): void
    {
        $first = Preset::DAILY_MIDNIGHT->expression('reports:generate');
        $again = Preset::DAILY_MIDNIGHT->expression('reports:generate');
        $other = Preset::DAILY_MIDNIGHT->expression('invoices:send');

        self::assertSame($first, $again);

        foreach ([$first, $other] as $expression) {
            $pattern = new Pattern($expression);

            self::assertSame(PatternKind::CRON, $pattern->kind);

            [$minute, $hour] = explode(' ', $expression);

            self::assertSame('0', $hour);
            self::assertGreaterThanOrEqual(0, (int) $minute);
            self::assertLessThanOrEqual(59, (int) $minute);
        }

        self::assertNotSame($first, $other);
    }

    #[Test]
    public function everyExpandedPresetIsAValidPattern(): void
    {
        foreach (Preset::cases() as $preset) {
            new Pattern($preset->expression('probe-id'));

            self::addToAssertionCount(1);
        }
    }
}
