<?php

declare(strict_types=1);

/**
 * One listener's run of one background event: the record that says whether it is waiting,
 * running, done or failed, and how often it was tried.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

final readonly class Publication
{
    /**
     * @param string $id The publication's own id
     * @param string $eventId The event's id, from its envelope
     * @param string $eventType The event's class
     * @param string $listener The listener's class
     * @param string $payload The event as stored; empty once the publication has completed
     * @param PublicationStatus $status Where it stands
     * @param int $attempts How many times a worker has started it
     * @param int $priority Higher is delivered first
     * @param int $delay Seconds to wait after recording before it may be delivered; read only when recording
     * @param string|null $availableAt When it may next be delivered, on the store's clock
     * @param string|null $leaseUntil Until when the relay or a worker holds it
     * @param string|null $lastError Why the last attempt failed
     * @param string|null $createdAt When it was recorded
     * @param string|null $completedAt When its listener finished
     */
    public function __construct(
        public string $id,
        public string $eventId,
        public string $eventType,
        public string $listener,
        public string $payload,
        public PublicationStatus $status = PublicationStatus::Pending,
        public int $attempts = 0,
        public int $priority = 0,
        public int $delay = 0,
        public string|null $availableAt = null,
        public string|null $leaseUntil = null,
        public string|null $lastError = null,
        public string|null $createdAt = null,
        public string|null $completedAt = null,
    ) {}

    /**
     * A new publication, waiting to be recorded, with a fresh id.
     *
     * @param string $eventId
     * @param string $eventType
     * @param string $listener
     * @param string $payload
     * @param int $priority
     * @param int $delay
     *
     * @return self
     */
    public static function pending(string $eventId, string $eventType, string $listener, string $payload, int $priority = 0, int $delay = 0): self
    {
        return new self(bin2hex(random_bytes(16)), $eventId, $eventType, $listener, $payload, priority: $priority, delay: $delay);
    }
}
