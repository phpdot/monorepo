<?php

declare(strict_types=1);

/**
 * A context provider that lets one execution unit build an entry while the others asking for it wait.
 *
 * Optional capability beside `ContextProviderInterface`: the DI container feature-detects it with `instanceof`.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Container;

use Closure;

interface ResolutionLockInterface
{
    /**
     * Runs the build while holding the entry; another unit asking for the same entry waits until it is released.
     *
     * The unit holding an entry MAY ask for it again; a wait closing a cycle of units, each waiting on an entry, MUST throw.
     *
     * @template T
     *
     * @param Closure(): T $build
     *
     * @return T
     */
    public function exclusive(string $id, Closure $build): mixed;
}
