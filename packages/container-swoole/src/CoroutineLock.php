<?php

declare(strict_types=1);

/**
 * Lets one coroutine build an entry while the other coroutines asking for it wait for the build to end.
 *
 * @internal
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Swoole;

use Closure;
use PHPdot\Container\Exception\ContainerException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

final class CoroutineLock
{
    /**
     * @var array<string, int> The coroutine building each entry.
     */
    private array $holders = [];

    /**
     * @var array<string, Channel<mixed>> Closed when the entry is released, which wakes every coroutine waiting on it.
     */
    private array $releases = [];

    /**
     * @var array<int, string> The entry each waiting coroutine waits for.
     */
    private array $waiting = [];

    /**
     * @template T
     *
     * @param Closure(): T $build
     *
     * @throws ContainerException When waiting would close a cycle of coroutines each holding what the next one needs.
     *
     * @return T
     */
    public function exclusive(string $id, Closure $build): mixed
    {
        $coroutine = Coroutine::getCid();

        if ($coroutine < 0 || ($this->holders[$id] ?? null) === $coroutine) {
            return $build();
        }

        $this->waitFor($id, $coroutine);

        $this->holders[$id] = $coroutine;
        $this->releases[$id] = new Channel(1);

        try {
            return $build();
        } finally {
            $release = $this->releases[$id];
            unset($this->holders[$id], $this->releases[$id]);
            $release->close();
        }
    }

    private function waitFor(string $id, int $coroutine): void
    {
        while (isset($this->holders[$id])) {
            $this->refuseCycle($id, $coroutine);
            $this->waiting[$coroutine] = $id;

            try {
                $this->releases[$id]->pop();
            } finally {
                unset($this->waiting[$coroutine]);
            }
        }
    }

    private function refuseCycle(string $id, int $coroutine): void
    {
        $path = [$id];
        $wanted = $id;

        while (isset($this->holders[$wanted])) {
            $holder = $this->holders[$wanted];

            if ($holder === $coroutine) {
                $chain = implode(' -> ', [$wanted, ...$path]);

                throw new ContainerException(
                    "Circular dependency detected across coroutines while resolving '{$id}': {$chain}.",
                );
            }

            if (!isset($this->waiting[$holder])) {
                return;
            }

            $wanted = $this->waiting[$holder];
            $path[] = $wanted;
        }
    }
}
