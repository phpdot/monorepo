<?php

declare(strict_types=1);

/**
 * The name of the unit of work the current coroutine runs: the request's method and path, the
 * socket message's event, the queued listener.
 *
 * A span is written and never read back, so whoever must say who is doing something — a pool
 * naming who holds its connections — asks this instead.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Logs;

interface CurrentWorkInterface
{
    /**
     * The name the running unit of work was started with, a child coroutine answering its nearest ancestor's; null
     * when nothing started one.
     */
    public function currentWork(): string|null;
}
