<?php

declare(strict_types=1);

/**
 * Runs work as someone else, and afterwards as whoever was running before.
 *
 * What picks up work another run left behind — a queue worker running a listener — asks for
 * this, so the work runs as the actor who caused it and the next piece of work does not.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Security;

use Throwable;

interface ActorRunnerInterface
{
    /**
     * Run the work as the actor written in the platform's actor format, such as `user:42`.
     *
     * Whoever was running before is running again when this returns or throws.
     *
     * @template T
     *
     * @param string $actor
     * @param callable(): T $work
     *
     * @throws Throwable When the text names nobody, or when the work throws
     *
     * @return T
     */
    public function runAs(string $actor, callable $work): mixed;
}
