<?php

declare(strict_types=1);

namespace PHPdot\Server\Tests\Unit;

use PHPdot\Server\Numbers\WorkerNumbers;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WorkerNumbersTest extends TestCase
{
    #[Test]
    public function aRoundHoldsWhatHappenedSinceTheOneBeforeIt(): void
    {
        $numbers = new WorkerNumbers();
        $numbers->handled('request', 'GET /drive', 0.2, false);
        $numbers->handled('request', 'GET /chat', 1.4, false);
        $numbers->handled('request', 'POST /members', 0.1, true);
        $numbers->handled('message', 'socket live.as_of', 0.05, false);
        $numbers->clockWasLate(0.3);
        $numbers->clockWasLate(0.1);

        $first = $numbers->round();
        $next = $numbers->round();

        self::assertEquals(['answered' => 2, 'failed' => 1, 'slow' => 1, 'slowest' => 1.4, 'slowest_what' => 'GET /chat'], $first['request']);
        self::assertEquals(['answered' => 1, 'failed' => 0, 'slow' => 0, 'slowest' => 0.05, 'slowest_what' => 'socket live.as_of'], $first['message']);
        self::assertSame(0.3, $first['clock_late']);
        self::assertEquals(['answered' => 0, 'failed' => 0, 'slow' => 0, 'slowest' => 0.0, 'slowest_what' => ''], $next['request']);
        self::assertSame(0.0, $next['clock_late']);
    }

    #[Test]
    public function aSourceIsAskedAtEveryRoundAndOneThatFailsLeavesTheOthers(): void
    {
        $numbers = new WorkerNumbers();
        $asked = 0;
        $numbers->source('breaks', static fn(): array => throw new RuntimeException('on purpose'));
        $numbers->source('pools', static function () use (&$asked): array {
            return ['asked' => ++$asked];
        });

        self::assertArrayNotHasKey('breaks', $numbers->round());
        self::assertSame(['asked' => 2], $numbers->round()['pools']);
    }

    /**
     * The share lies between the ones measured just inside and just outside the round, however busy the machine is.
     */
    #[Test]
    public function aWorkerThatComputesSaysHowMuchOfTheProcessorItTook(): void
    {
        [$outerClock, $outerBusy] = [microtime(true), self::processor()];
        $numbers = new WorkerNumbers();
        [$innerClock, $innerBusy] = [microtime(true), self::processor()];

        while (self::processor() < $innerBusy + 0.05) {
            hash('sha256', 'busy');
        }

        $innerShare = [self::processor() - $innerBusy, microtime(true) - $innerClock];
        $share = $numbers->round()['processor'];
        $outerShare = [self::processor() - $outerBusy, microtime(true) - $outerClock];

        self::assertGreaterThanOrEqual($innerShare[0] / $outerShare[1] - 0.001, $share);
        self::assertLessThanOrEqual($outerShare[0] / $innerShare[1] + 0.001, $share);
    }

    private static function processor(): float
    {
        $used = getrusage();
        self::assertIsArray($used);

        $seconds = 0.0;

        foreach (['ru_utime.tv_sec' => 1, 'ru_stime.tv_sec' => 1, 'ru_utime.tv_usec' => 1e6, 'ru_stime.tv_usec' => 1e6] as $part => $of) {
            $value = $used[$part] ?? null;
            self::assertIsInt($value);
            $seconds += $value / $of;
        }

        return $seconds;
    }
}
