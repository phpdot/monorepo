<?php

declare(strict_types=1);

/**
 * Moves the publications that are due from the store to the workers.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Contract;

interface RelayInterface
{
    /**
     * One pass: claim what is due and hand each id to the transport.
     *
     * @return int How many were handed over
     */
    public function relay(): int;
}
