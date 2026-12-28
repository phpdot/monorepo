<?php

declare(strict_types=1);

/**
 * Where the parts of a worker say what they carry, so one round of numbers holds all of them: a pool its connections,
 * a router the messages it answered.
 *
 * The server gathers them and never learns whose they are; a part gives them only when the container binds this.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Server;

use Closure;

interface WorkerNumbersInterface
{
    /**
     * Name numbers to ask for at every round. A name given again replaces the first.
     *
     * @param Closure(): array<string, mixed> $numbers What stands now, and what happened since it was last asked
     */
    public function source(string $name, Closure $numbers): void;

    /**
     * One unit of work is over.
     *
     * @param string $kind What it was: `request`, `message`
     * @param string $what Its name, as the log says it, told when it is the slowest of its round
     */
    public function handled(string $kind, string $what, float $seconds, bool $failed): void;
}
