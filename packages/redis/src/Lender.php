<?php

declare(strict_types=1);

/**
 * A pool as a connection sees it: one of its connections for one act, given back when the act is answered, whatever
 * its answer. Nothing is held between two acts, so nobody waits for anything else with a connection in hand.
 *
 * @internal
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Redis;

use Closure;
use PHPdot\Redis\Exception\LentConnectionException;

final class Lender
{
    /**
     * @var array<int, true> Who holds one now, since two coroutines may share a client and each waits only for its own
     */
    private array $holding = [];

    /**
     * @param Closure(): RedisConnection $borrow
     * @param Closure(RedisConnection): void $giveBack
     * @param Closure(): (int|null) $who The coroutine that asks, or null outside one
     */
    public function __construct(
        private readonly Closure $borrow,
        private readonly Closure $giveBack,
        private readonly Closure $who,
    ) {}

    /**
     * The coroutine that asks, -1 outside one.
     */
    public function who(): int
    {
        return ($this->who)() ?? -1;
    }

    /**
     * @template T
     *
     * @param Closure(RedisConnection): T $act
     *
     * @throws LentConnectionException When asked from inside an act, which already holds one
     *
     * @return T
     */
    public function lend(Closure $act): mixed
    {
        $who = $this->who();

        if (isset($this->holding[$who])) {
            throw LentConnectionException::insideTogether();
        }

        $connection = ($this->borrow)();
        $this->holding[$who] = true;

        try {
            return $act($connection);
        } finally {
            unset($this->holding[$who]);
            ($this->giveBack)($connection);
        }
    }
}
