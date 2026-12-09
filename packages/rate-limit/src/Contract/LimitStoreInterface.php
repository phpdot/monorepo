<?php

declare(strict_types=1);

/**
 * Where the counters live. Every method is one step in the store, so two callers at the same
 * instant never read a count the other is about to change.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Contract;

interface LimitStoreInterface
{
    /**
     * Counts one more use and gives the count after it. A counter that starts here, or has no
     * end, ends after so many seconds.
     */
    public function count(string $key, int $seconds): int;

    /**
     * Takes one use back, never below zero. The window's end does not move.
     */
    public function uncount(string $key): void;

    /**
     * The uses counted in the current window.
     */
    public function used(string $key): int;

    /**
     * The seconds until the window ends; zero when nothing is counted.
     */
    public function left(string $key): int;

    public function clear(string $key): void;
}
