<?php

declare(strict_types=1);

/**
 * What a worker holds from one request to the next, and lets go of in every worker of every server when it changes.
 *
 * It is for what is the same for everybody and changes seldom: a list of languages. Never for who asks, or for what
 * decides what they may do: those are asked anew each time.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Server;

use Closure;

interface WorkerMemoryInterface
{
    /**
     * What is held under a name, or what the closure reads. It is held only while this worker is sure to be told of a
     * change, so where it cannot be, it is read each time.
     *
     * @template T
     *
     * @param string $name What it is, one name for one thing in the whole application
     * @param Closure(): T $read
     *
     * @return T
     */
    public function get(string $name, Closure $read): mixed;

    /**
     * Has every worker of every server let go of what it holds under a name: called by whoever hears that it changed.
     */
    public function forget(string $name): void;
}
