<?php

declare(strict_types=1);

/**
 * Swoole Context Provider
 *
 * Returns a SwooleContext when inside a coroutine,
 * or an ArrayContext fallback when outside (CLI, bootstrap).
 * It also holds the lock that makes concurrent builds of one entry wait.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Swoole;

use Closure;
use PHPdot\Container\Context\ArrayContext;
use PHPdot\Container\Exception\ContainerException;
use PHPdot\Contracts\Container\ContextInterface;
use PHPdot\Contracts\Container\ContextProviderInterface;
use PHPdot\Contracts\Container\ResolutionLockInterface;
use Swoole\Coroutine;

final class SwooleContextProvider implements ContextProviderInterface, ResolutionLockInterface
{
    private ArrayContext|null $fallback = null;

    private readonly CoroutineLock $lock;

    public function __construct()
    {
        $this->lock = new CoroutineLock();
    }

    /**
     * Get the context for the current execution unit.
     *
     * Inside a coroutine: returns a SwooleContext backed by Coroutine::getContext().
     * Outside a coroutine: returns a shared ArrayContext fallback.
     *
     * @return ContextInterface
     */
    public function getContext(): ContextInterface
    {
        if (Coroutine::getCid() > 0) {
            return new SwooleContext();
        }

        $this->fallback ??= new ArrayContext();

        return $this->fallback;
    }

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
        return $this->lock->exclusive($id, $build);
    }
}
