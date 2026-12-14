<?php

declare(strict_types=1);

/**
 * Work that must happen only once what the caller wrote is kept: run after the outermost transaction commits,
 * dropped when it rolls back, and run at once when no transaction is open. A package that must tell the world
 * about a change (publish an event) asks for this, so nothing is told about a change that was undone.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Database;

use Closure;

interface AfterCommitInterface
{
    /**
     * @param Closure(): void $work
     *
     * @return void
     */
    public function afterCommit(Closure $work): void;
}
