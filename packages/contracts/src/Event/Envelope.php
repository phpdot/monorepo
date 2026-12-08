<?php

declare(strict_types=1);

/**
 * What every background event carries: its own id, when it happened, the workspace, the acting
 * user and the trace it belongs to.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

final readonly class Envelope
{
    /**
     * @param string $event_id Sixteen random bytes as hexadecimal; with the listener, the key that runs it once
     * @param string $occurred_at When the event happened
     * @param string|null $workspace_id The workspace it happened in, when there is one
     * @param string|null $actor_id Who caused it, when someone did
     * @param string $traceparent The trace the event belongs to
     */
    public function __construct(
        public string $event_id,
        public string $occurred_at,
        public string|null $workspace_id,
        public string|null $actor_id,
        public string $traceparent,
    ) {}

    /**
     * A new envelope with a fresh event id.
     *
     * @param string $occurred_at
     * @param string|null $workspace_id
     * @param string|null $actor_id
     * @param string $traceparent
     *
     * @return self
     */
    public static function seal(string $occurred_at, string|null $workspace_id, string|null $actor_id, string $traceparent): self
    {
        return new self(bin2hex(random_bytes(16)), $occurred_at, $workspace_id, $actor_id, $traceparent);
    }
}
