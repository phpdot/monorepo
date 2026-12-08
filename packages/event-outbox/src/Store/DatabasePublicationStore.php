<?php

declare(strict_types=1);

/**
 * The publication registry in a database table.
 *
 * It records on the connection it is given, so inside the caller's transaction the publications
 * commit or roll back with the change that caused them. Claiming is a plain conditional UPDATE
 * with a lease, which behaves the same on MySQL, PostgreSQL and SQLite and lets several relays
 * and workers run at once: a row is taken only by the one whose UPDATE changed it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Store;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationStatus;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Database\DatabaseConnection;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use Throwable;

#[Scoped]
#[Binds(PublicationStoreInterface::class)]
final readonly class DatabasePublicationStore implements PublicationStoreInterface
{
    private const int ERROR_LENGTH = 2000;

    private Dialect $dialect;

    public function __construct(
        private DatabaseConnection $connection,
        private EventOutboxConfig $config = new EventOutboxConfig(),
    ) {
        $this->dialect = new Dialect($connection->getDriverName());
    }

    public function record(array $publications): void
    {
        foreach ($publications as $publication) {
            $this->connection->affectingStatement(
                sprintf(
                    "INSERT INTO %s (id, event_id, event_type, listener, payload, status, attempts, priority, available_at, created_at)
                     VALUES (?, ?, ?, ?, ?, 'pending', 0, ?, %s, %s)%s",
                    $this->config->table,
                    $this->dialect->shifted(max(0, $publication->delay)),
                    $this->dialect->now(),
                    $this->dialect->keepExisting(),
                ),
                [$publication->id, $publication->eventId, $publication->eventType, $publication->listener, $publication->payload, $publication->priority],
            );
        }
    }

    public function claim(int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $due = $this->due();
        $claimed = [];

        $candidates = $this->connection->select(sprintf(
            'SELECT id FROM %s WHERE %s ORDER BY priority DESC, available_at ASC LIMIT %d',
            $this->config->table,
            $due,
            $limit,
        ))->all();

        foreach ($candidates as $row) {
            $id = Columns::string($row, 'id');

            $taken = $this->connection->affectingStatement(
                sprintf(
                    "UPDATE %s SET status = 'queued', lease_until = %s WHERE id = ? AND (%s)",
                    $this->config->table,
                    $this->dialect->shifted($this->config->queuedLeaseSeconds),
                    $due,
                ),
                [$id],
            );

            $publication = $taken === 1 ? $this->find($id) : null;

            if ($publication !== null) {
                $claimed[] = $publication;
            }
        }

        return $claimed;
    }

    public function start(string $id): Publication|null
    {
        $started = $this->connection->affectingStatement(
            sprintf(
                "UPDATE %s SET status = 'processing', attempts = attempts + 1, lease_until = %s WHERE id = ? AND status = 'queued'",
                $this->config->table,
                $this->dialect->shifted($this->config->processingLeaseSeconds),
            ),
            [$id],
        );

        return $started === 1 ? $this->find($id) : null;
    }

    public function complete(string $id): void
    {
        $this->connection->affectingStatement(
            sprintf(
                "UPDATE %s SET status = 'completed', completed_at = %s, payload = '', lease_until = NULL, last_error = NULL WHERE id = ? AND status = 'processing'",
                $this->config->table,
                $this->dialect->now(),
            ),
            [$id],
        );
    }

    public function fail(string $id, Throwable $reason, bool $permanent = false): void
    {
        $error = mb_strcut($reason::class . ': ' . mb_scrub($reason->getMessage()), 0, self::ERROR_LENGTH);

        if ($permanent) {
            $this->connection->affectingStatement(
                sprintf("UPDATE %s SET status = 'failed', lease_until = NULL, last_error = ? WHERE id = ? AND status = 'processing'", $this->config->table),
                [$error, $id],
            );

            return;
        }

        $attempts = $this->find($id)->attempts ?? 1;

        $this->connection->affectingStatement(
            sprintf(
                "UPDATE %s SET status = 'pending', available_at = %s, lease_until = NULL, last_error = ? WHERE id = ? AND status = 'processing'",
                $this->config->table,
                $this->dialect->shifted($this->config->backoffAfter($attempts)),
            ),
            [$error, $id],
        );
    }

    public function failed(int $limit = 100): array
    {
        return $this->all(sprintf(
            "SELECT * FROM %s WHERE status = 'failed' ORDER BY created_at DESC, id DESC LIMIT %d",
            $this->config->table,
            max(1, $limit),
        ));
    }

    public function retry(string $id): bool
    {
        return $this->connection->affectingStatement(
            sprintf(
                "UPDATE %s SET status = 'pending', attempts = 0, available_at = %s, lease_until = NULL, last_error = NULL WHERE id = ? AND status = 'failed'",
                $this->config->table,
                $this->dialect->now(),
            ),
            [$id],
        ) === 1;
    }

    public function prune(int $olderThanSeconds): int
    {
        return $this->connection->affectingStatement(sprintf(
            "DELETE FROM %s WHERE status = 'completed' AND completed_at <= %s",
            $this->config->table,
            $this->dialect->shifted(-max(0, $olderThanSeconds)),
        ));
    }

    public function stuck(int $limit = 100): array
    {
        return $this->all(sprintf(
            "SELECT * FROM %s WHERE status IN ('queued', 'processing') AND lease_until <= %s ORDER BY lease_until ASC LIMIT %d",
            $this->config->table,
            $this->dialect->now(),
            max(1, $limit),
        ));
    }

    public function counts(): array
    {
        $counts = [];

        foreach ($this->connection->select(sprintf('SELECT status, COUNT(*) AS total FROM %s GROUP BY status', $this->config->table))->all() as $row) {
            $counts[Columns::string($row, 'status')] = Columns::int($row, 'total');
        }

        return $counts;
    }

    /**
     * The condition of a publication that may be claimed: pending and available, or held by a
     * lease that has run out.
     *
     * @return string
     */
    private function due(): string
    {
        $now = $this->dialect->now();

        return "(status = 'pending' AND available_at <= {$now}) OR (status IN ('queued', 'processing') AND lease_until <= {$now})";
    }

    private function find(string $id): Publication|null
    {
        return $this->all(sprintf('SELECT * FROM %s WHERE id = ?', $this->config->table), [$id])[0] ?? null;
    }

    /**
     * @param string $sql
     * @param list<string> $bindings
     *
     * @return list<Publication>
     */
    private function all(string $sql, array $bindings = []): array
    {
        $publications = [];

        foreach ($this->connection->select($sql, $bindings)->all() as $row) {
            $publications[] = new Publication(
                id: Columns::string($row, 'id'),
                eventId: Columns::string($row, 'event_id'),
                eventType: Columns::string($row, 'event_type'),
                listener: Columns::string($row, 'listener'),
                payload: Columns::string($row, 'payload'),
                status: PublicationStatus::from(Columns::string($row, 'status')),
                attempts: Columns::int($row, 'attempts'),
                priority: Columns::int($row, 'priority'),
                availableAt: Columns::nullableString($row, 'available_at'),
                leaseUntil: Columns::nullableString($row, 'lease_until'),
                lastError: Columns::nullableString($row, 'last_error'),
                createdAt: Columns::nullableString($row, 'created_at'),
                completedAt: Columns::nullableString($row, 'completed_at'),
            );
        }

        return $publications;
    }
}
