<?php

declare(strict_types=1);

/**
 * Where the dispatcher hands an event's background listener runs, one publication per listener. A store records
 * them in the caller's transaction (an outbox: kept or lost with the change that caused them); a publisher sends
 * them to the broker once the caller's transaction has committed, and never when it rolls back.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

interface PublicationRecorderInterface
{
    /**
     * Take the publications of one event: recorded with the caller's transaction, or sent after it commits.
     *
     * @param list<Publication> $publications
     *
     * @return void
     */
    public function record(array $publications): void;
}
