<?php

declare(strict_types=1);

/**
 * Carries a publication's id, and nothing else, from the relay to the workers.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

interface PublicationTransportInterface
{
    /**
     * Hand a publication's id to the workers.
     *
     * @param string $publicationId
     * @param int $priority Higher is delivered first
     *
     * @return void
     */
    public function publish(string $publicationId, int $priority = 0): void;

    /**
     * Receive ids until stopped, one at a time. An id is settled once the handler returns,
     * whatever it did: success and failure are recorded in the store, not here.
     *
     * @param callable(string): void $handler
     *
     * @return void
     */
    public function consume(callable $handler): void;
}
