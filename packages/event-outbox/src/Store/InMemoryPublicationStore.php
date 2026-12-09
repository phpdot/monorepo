<?php

declare(strict_types=1);

/**
 * The publication registry in memory, for tests: the same rules as the database store, with a
 * clock the test moves by hand. Nothing here survives the process, and nothing is transactional.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Store;

use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationStatus;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use Throwable;

final class InMemoryPublicationStore implements PublicationStoreInterface
{
    private const int ERROR_LENGTH = 2000;

    /**
     * @var array<string, array{publication: Publication, available: int, lease: int|null, created: int, completed: int|null}>
     */
    private array $rows = [];

    private int $now = 1_800_000_000;

    public function __construct(
        private readonly EventOutboxConfig $config = new EventOutboxConfig(),
    ) {}

    /**
     * Move the clock forward.
     *
     * @param int $seconds
     *
     * @return void
     */
    public function advance(int $seconds): void
    {
        $this->now += max(0, $seconds);
    }

    /**
     * Every publication, in the order it was recorded.
     *
     * @return list<Publication>
     */
    public function all(): array
    {
        return array_map($this->read(...), array_keys($this->rows));
    }

    /**
     * One publication as it stands now.
     *
     * @param string $id
     *
     * @return Publication|null
     */
    public function find(string $id): Publication|null
    {
        return isset($this->rows[$id]) ? $this->read($id) : null;
    }

    public function record(array $publications): void
    {
        foreach ($publications as $publication) {
            foreach ($this->rows as $row) {
                if ($row['publication']->eventId === $publication->eventId && $row['publication']->listener === $publication->listener) {
                    continue 2;
                }
            }

            if (isset($this->rows[$publication->id])) {
                continue;
            }

            $this->rows[$publication->id] = [
                'publication' => $this->with($publication, PublicationStatus::PENDING, 0, $publication->payload, null),
                'available' => $this->now + max(0, $publication->delay),
                'lease' => null,
                'created' => $this->now,
                'completed' => null,
            ];
        }
    }

    public function claim(int $limit): array
    {
        $due = array_filter($this->rows, fn(array $row): bool => match ($row['publication']->status) {
            PublicationStatus::PENDING => $row['available'] <= $this->now,
            PublicationStatus::QUEUED, PublicationStatus::PROCESSING => $row['lease'] !== null && $row['lease'] <= $this->now,
            default => false,
        });

        uasort($due, static fn(array $a, array $b): int => [$b['publication']->priority, $a['available']] <=> [$a['publication']->priority, $b['available']]);

        $claimed = [];

        foreach (array_slice(array_keys($due), 0, max(0, $limit)) as $id) {
            $row = $this->rows[$id];
            $row['publication'] = $this->with($row['publication'], PublicationStatus::QUEUED, $row['publication']->attempts, $row['publication']->payload, $row['publication']->lastError);
            $row['lease'] = $this->now + $this->config->queuedLeaseSeconds;
            $this->rows[$id] = $row;
            $claimed[] = $this->read($id);
        }

        return $claimed;
    }

    public function start(string $id): Publication|null
    {
        $row = $this->rows[$id] ?? null;

        if ($row === null || $row['publication']->status !== PublicationStatus::QUEUED) {
            return null;
        }

        $row['publication'] = $this->with($row['publication'], PublicationStatus::PROCESSING, $row['publication']->attempts + 1, $row['publication']->payload, $row['publication']->lastError);
        $row['lease'] = $this->now + $this->config->processingLeaseSeconds;
        $this->rows[$id] = $row;

        return $this->read($id);
    }

    public function complete(string $id): void
    {
        $row = $this->processing($id);

        if ($row === null) {
            return;
        }

        $row['publication'] = $this->with($row['publication'], PublicationStatus::COMPLETED, $row['publication']->attempts, '', null);
        $row['lease'] = null;
        $row['completed'] = $this->now;
        $this->rows[$id] = $row;
    }

    public function fail(string $id, Throwable $reason, bool $permanent = false): void
    {
        $row = $this->processing($id);

        if ($row === null) {
            return;
        }

        $error = mb_strcut($reason::class . ': ' . mb_scrub($reason->getMessage()), 0, self::ERROR_LENGTH);
        $attempts = $row['publication']->attempts;

        $row['publication'] = $this->with($row['publication'], $permanent ? PublicationStatus::FAILED : PublicationStatus::PENDING, $attempts, $row['publication']->payload, $error);
        $row['lease'] = null;

        if (!$permanent) {
            $row['available'] = $this->now + $this->config->backoffAfter($attempts);
        }

        $this->rows[$id] = $row;
    }

    public function failed(int $limit = 100): array
    {
        $failed = array_filter($this->all(), static fn(Publication $one): bool => $one->status === PublicationStatus::FAILED);

        return array_slice(array_reverse($failed), 0, max(1, $limit));
    }

    public function retry(string $id): bool
    {
        $row = $this->rows[$id] ?? null;

        if ($row === null || $row['publication']->status !== PublicationStatus::FAILED) {
            return false;
        }

        $row['publication'] = $this->with($row['publication'], PublicationStatus::PENDING, 0, $row['publication']->payload, null);
        $row['available'] = $this->now;
        $row['lease'] = null;
        $this->rows[$id] = $row;

        return true;
    }

    public function prune(int $olderThanSeconds): int
    {
        $before = count($this->rows);
        $cutoff = $this->now - max(0, $olderThanSeconds);

        $this->rows = array_filter(
            $this->rows,
            static fn(array $row): bool => !($row['publication']->status === PublicationStatus::COMPLETED && $row['completed'] !== null && $row['completed'] <= $cutoff),
        );

        return $before - count($this->rows);
    }

    public function stuck(int $limit = 100): array
    {
        $stuck = [];

        foreach ($this->rows as $id => $row) {
            if (in_array($row['publication']->status, [PublicationStatus::QUEUED, PublicationStatus::PROCESSING], true) && $row['lease'] !== null && $row['lease'] <= $this->now) {
                $stuck[] = $this->read($id);
            }
        }

        return array_slice($stuck, 0, max(1, $limit));
    }

    public function counts(): array
    {
        $counts = [];

        foreach ($this->rows as $row) {
            $status = $row['publication']->status->value;
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @return array{publication: Publication, available: int, lease: int|null, created: int, completed: int|null}|null
     */
    private function processing(string $id): array|null
    {
        $row = $this->rows[$id] ?? null;

        return $row !== null && $row['publication']->status === PublicationStatus::PROCESSING ? $row : null;
    }

    private function with(Publication $publication, PublicationStatus $status, int $attempts, string $payload, string|null $lastError): Publication
    {
        return new Publication(
            id: $publication->id,
            eventId: $publication->eventId,
            eventType: $publication->eventType,
            listener: $publication->listener,
            payload: $payload,
            status: $status,
            attempts: $attempts,
            priority: $publication->priority,
            lastError: $lastError,
        );
    }

    private function read(string $id): Publication
    {
        $row = $this->rows[$id];
        $publication = $row['publication'];

        return new Publication(
            id: $publication->id,
            eventId: $publication->eventId,
            eventType: $publication->eventType,
            listener: $publication->listener,
            payload: $publication->payload,
            status: $publication->status,
            attempts: $publication->attempts,
            priority: $publication->priority,
            availableAt: gmdate('Y-m-d H:i:s', $row['available']),
            leaseUntil: $row['lease'] === null ? null : gmdate('Y-m-d H:i:s', $row['lease']),
            lastError: $publication->lastError,
            createdAt: gmdate('Y-m-d H:i:s', $row['created']),
            completedAt: $row['completed'] === null ? null : gmdate('Y-m-d H:i:s', $row['completed']),
        );
    }
}
