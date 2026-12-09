<?php

declare(strict_types=1);

/**
 * Runs work as one unit against the store: everything it wrote is kept when it returns, and
 * nothing is kept when it throws.
 *
 * A package that must change state and record an event together asks for this, so it needs no
 * database of its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Database;

use Closure;
use Throwable;

interface TransactionInterface
{
    /**
     * Run the work in a transaction and return what it returned.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @throws Throwable What the work threw, after everything it wrote was undone
     *
     * @return T
     */
    public function transaction(Closure $work): mixed;
}
