<?php

declare(strict_types=1);

/**
 * Keeps a worker's numbers in Redis every ten seconds, when `numbers` is on.
 *
 * Beside every request and never in one: a connection of its own, a coroutine for each round, and a watchdog that ends
 * a round Redis does not answer. That round is lost and nobody notices. Its clock is a timer asked for every tenth of a
 * second: how late it rings is how long everybody else in the worker waited for their turn.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Numbers;

use Closure;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Redis\RedisConnection;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Cluster\Heartbeat;
use PHPdot\Server\Cluster\OwnRedis;
use PHPdot\Server\Config\HttpServerConfig;
use PHPdot\Server\Config\ServerConfig;
use PHPdot\Server\Event\WorkerStarted;
use Psr\Container\ContainerInterface;
use Swoole\Coroutine;
use Swoole\Timer;
use Throwable;

#[ServerListener]
#[Singleton]
final class NumbersRound
{
    private const int CLOCK_MS = 100;

    /**
     * @var list<int>
     */
    private array $ticks = [];

    /**
     * @var array<int, int> The round under way, with its watchdog
     */
    private array $underWay = [];

    private float $rang = 0.0;

    /**
     * @param int $everyMs How often a round is kept
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly WorkerNumbers $numbers,
        private readonly ServerConfig $master,
        private readonly HttpServerConfig $http,
        private readonly int $everyMs = 10_000,
    ) {}

    public function __invoke(WorkerStarted $event): void
    {
        if (!$this->master->numbers) {
            return;
        }

        $redis = OwnRedis::open($this->container, $this->master->numbersConnection);
        $node = Heartbeat::identity($this->master, $this->http);
        $worker = $event->workerId;
        $this->rang = self::now();
        $this->numbers->begin();

        $this->every(self::CLOCK_MS, function (): void {
            $now = self::now();
            $this->numbers->clockWasLate($now - $this->rang - self::CLOCK_MS / 1000);
            $this->rang = $now;
        });
        $this->every($this->everyMs, function () use ($redis, $node, $worker): void {
            $round = $this->numbers->round();
            $this->bounded(static function () use ($redis, $node, $worker, $round): void {
                self::keep($redis, $node, $worker, $round);
            });
        });
    }

    /**
     * Leave no timer and no round behind: either would hold the exiting worker open.
     */
    public function halt(): void
    {
        foreach ($this->ticks as $tick) {
            Timer::clear($tick);
        }

        $this->ticks = [];

        foreach ($this->underWay as $coroutine => $watchdog) {
            Timer::clear($watchdog);

            if (Coroutine::exists($coroutine)) {
                Coroutine::cancel($coroutine);
            }
        }

        $this->underWay = [];
    }

    /**
     * A connection that failed in the middle may still have an answer on the way, which the next round would read as
     * its own: it is closed.
     *
     * @param array<string, mixed> $round
     */
    private static function keep(RedisConnection $redis, string $node, int $worker, array $round): void
    {
        try {
            if (!$redis->isConnected()) {
                $redis->connect();
            }

            NumbersKept::keep($redis->getClient(), $node, $worker, $round, time());
        } catch (Throwable) {
            $redis->close();
        }

        if (Coroutine::isCanceled()) {
            $redis->close();
        }
    }

    /**
     * Ended after half a round at most, so two are never under way on one connection.
     *
     * @param Closure(): void $work
     */
    private function bounded(Closure $work): void
    {
        $coroutine = Coroutine::create(function () use ($work): void {
            try {
                $work();
            } finally {
                $this->over(Coroutine::getCid());
            }
        });

        if ($coroutine === false || !Coroutine::exists($coroutine)) {
            return;
        }

        $watchdog = Timer::after(intdiv($this->everyMs, 2), function () use ($coroutine): void {
            unset($this->underWay[$coroutine]);

            if (Coroutine::exists($coroutine)) {
                Coroutine::cancel($coroutine);
            }
        });

        if ($watchdog !== false) {
            $this->underWay[$coroutine] = $watchdog;
        }
    }

    private function over(int $coroutine): void
    {
        if (isset($this->underWay[$coroutine])) {
            Timer::clear($this->underWay[$coroutine]);
            unset($this->underWay[$coroutine]);
        }
    }

    /**
     * @param Closure(): void $act
     */
    private function every(int $milliseconds, Closure $act): void
    {
        $tick = Timer::tick($milliseconds, $act);

        if ($tick !== false) {
            $this->ticks[] = $tick;
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
