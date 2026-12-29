<?php

declare(strict_types=1);

/**
 * WorkerStarted — A worker process has started — fires post-fork, inside the worker.
 * Delivered synchronously to #[ServerListener] classes by the ListenerBridge.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Event;

use Closure;
use PHPdot\Server\Server;
use Swoole\Coroutine;
use Swoole\Runtime;

final readonly class WorkerStarted
{
    /**
     * Create the event.
     *
     * @param Server $server The running server
     * @param int $workerId The worker id
     */
    public function __construct(
        public readonly Server $server,
        public readonly int $workerId,
    ) {}

    /**
     * Do what a worker does once, before it takes its first request. Nothing the work reads yields: a read that did
     * would let requests in halfway, each to do the same work again or to hold what it has while it waits for it.
     * Outside a coroutine nothing yields, and the flags Swoole remembers there would switch the hooks on.
     *
     * @param Closure(): void $work Reading and working out alone: whatever it waits for stops the whole worker
     *
     * @return void
     */
    public function undisturbed(Closure $work): void
    {
        if (Coroutine::getCid() < 0) {
            $work();

            return;
        }

        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags(0);

        try {
            $work();
        } finally {
            Runtime::setHookFlags($flags);
        }
    }
}
