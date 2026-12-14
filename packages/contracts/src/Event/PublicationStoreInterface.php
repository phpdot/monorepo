<?php

declare(strict_types=1);

/**
 * The registry of background listener runs: one publication per listener per event. It deals in
 * publications and strings, never in event objects, and every time in it is the store's own clock.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

use Override;
use Throwable;

interface PublicationStoreInterface extends PublicationRecorderInterface
{
    /**
     * Record new publications as pending, inside the caller's transaction when one is open: they
     * are kept or lost together with the change that caused them. An event and listener already
     * recorded are not recorded twice.
     *
     * @param list<Publication> $publications
     *
     * @return void
     */
    #[Override]
    public function record(array $publications): void;

    /**
     * Take up to that many publications that are due — pending and available, or held by a lease
     * that has run out — and mark them queued. Highest priority first.
     *
     * @param int $limit
     *
     * @return list<Publication>
     */
    public function claim(int $limit): array;

    /**
     * A worker takes a queued publication: it becomes processing, its attempts go up by one.
     *
     * @param string $id
     *
     * @return Publication|null Null when it is unknown or not startable: done, failed, or held by another worker
     */
    public function start(string $id): Publication|null;

    /**
     * The listener finished: the publication is completed and its payload is cleared.
     *
     * @param string $id
     *
     * @return void
     */
    public function complete(string $id): void;

    /**
     * The listener failed: the publication waits for its next attempt, or is failed for good.
     *
     * @param string $id
     * @param Throwable $reason
     * @param bool $permanent True when it must not be tried again
     *
     * @return void
     */
    public function fail(string $id, Throwable $reason, bool $permanent = false): void;

    /**
     * The failed publications, newest first.
     *
     * @param int $limit
     *
     * @return list<Publication>
     */
    public function failed(int $limit = 100): array;

    /**
     * Make a failed publication pending again, with its attempts reset.
     *
     * @param string $id
     *
     * @return bool False when it is unknown or not failed
     */
    public function retry(string $id): bool;

    /**
     * Delete the publications completed more than that many seconds ago.
     *
     * @param int $olderThanSeconds
     *
     * @return int How many were deleted
     */
    public function prune(int $olderThanSeconds): int;

    /**
     * The publications held by a lease that has run out: queued and never started, or started
     * and never finished.
     *
     * @param int $limit
     *
     * @return list<Publication>
     */
    public function stuck(int $limit = 100): array;

    /**
     * How many publications stand at each status.
     *
     * @return array<string, int> Keyed by the status value
     */
    public function counts(): array;
}
