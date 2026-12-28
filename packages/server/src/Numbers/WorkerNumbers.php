<?php

declare(strict_types=1);

/**
 * What one worker carries, gathered while it works and read once a round: the requests and messages it answered, how
 * late its own clock is, and whatever its other parts named a source for.
 *
 * Counting costs a few additions a request. A round is what happened since the one before it, beside what stands now.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Numbers;

use Closure;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Server\WorkerNumbersInterface;
use Swoole\Coroutine;
use Throwable;

#[Singleton]
#[Binds(WorkerNumbersInterface::class)]
final class WorkerNumbers implements WorkerNumbersInterface
{
    public const string REQUEST = 'request';

    public const string MESSAGE = 'message';

    /**
     * Seconds after which an answer counts as slow.
     */
    public const float SLOW = 1.0;

    private const array NONE = ['answered' => 0, 'failed' => 0, 'slow' => 0, 'slowest' => 0.0, 'slowest_what' => ''];

    /**
     * @var array<string, Closure(): array<string, mixed>>
     */
    private array $sources = [];

    /**
     * @var array<string, array{answered: int, failed: int, slow: int, slowest: float, slowest_what: string}>
     */
    private array $handled = [self::REQUEST => self::NONE, self::MESSAGE => self::NONE];

    private float $clockLate = 0.0;

    private float $began;

    private float $busy;

    public function __construct()
    {
        $this->begin();
    }

    /**
     * The first round counts from here. A worker says it as it starts: built before the fork, this holds the master's
     * time and processor, and a worker's processor begins at nothing.
     */
    public function begin(): void
    {
        $this->began = microtime(true);
        $this->busy = self::processor();
    }

    public function source(string $name, Closure $numbers): void
    {
        $this->sources[$name] = $numbers;
    }

    public function handled(string $kind, string $what, float $seconds, bool $failed): void
    {
        $so = $this->handled[$kind] ?? self::NONE;
        $so[$failed ? 'failed' : 'answered']++;

        if ($seconds > self::SLOW) {
            $so['slow']++;
        }

        if ($seconds > $so['slowest']) {
            $so['slowest'] = $seconds;
            $so['slowest_what'] = $what;
        }

        $this->handled[$kind] = $so;
    }

    /**
     * How late a timer of this worker rang: what a worker that computes, or waits without yielding, does to everybody
     * it serves.
     */
    public function clockWasLate(float $seconds): void
    {
        $this->clockLate = max($this->clockLate, $seconds);
    }

    /**
     * What stands now and what happened since the round before; the next one begins here.
     *
     * @return array<string, mixed>
     */
    public function round(): array
    {
        $now = microtime(true);
        $busy = self::processor();
        $seconds = max(0.001, $now - $this->began);
        $running = Coroutine::stats()['coroutine_num'] ?? 0;

        $round = [
            'at' => round($now, 3),
            'seconds' => round($seconds, 3),
            'pid' => (int) getmypid(),
            ...array_map(static fn(array $so): array => ['slowest' => round($so['slowest'], 4)] + $so, $this->handled),
            'coroutines' => $running,
            'memory' => memory_get_usage(true),
            'processor' => round(($busy - $this->busy) / $seconds, 3),
            'clock_late' => round($this->clockLate, 4),
        ];

        foreach ($this->sources as $name => $source) {
            try {
                $round[$name] = $source();
            } catch (Throwable) {
            }
        }

        $this->handled = [self::REQUEST => self::NONE, self::MESSAGE => self::NONE];
        $this->clockLate = 0.0;
        $this->began = $now;
        $this->busy = $busy;

        return $round;
    }

    /**
     * Seconds of the processor this process has used.
     */
    private static function processor(): float
    {
        $used = getrusage();

        if ($used === false) {
            return 0.0;
        }

        $seconds = 0.0;

        foreach (['ru_utime.tv_sec' => 1, 'ru_stime.tv_sec' => 1, 'ru_utime.tv_usec' => 1e6, 'ru_stime.tv_usec' => 1e6] as $part => $of) {
            $value = $used[$part] ?? 0;
            $seconds += is_numeric($value) ? (float) $value / $of : 0.0;
        }

        return $seconds;
    }
}
