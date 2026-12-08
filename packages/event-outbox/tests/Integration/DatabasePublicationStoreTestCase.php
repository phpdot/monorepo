<?php

declare(strict_types=1);

/**
 * The database store against a real database: the shared rules, plus what only a database has —
 * the caller's transaction, installing, and two stores racing for the same rows.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationStatus;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Database\DatabaseConnection;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\Store\DatabasePublicationStore;
use PHPdot\EventOutbox\Store\OutboxSchema;
use PHPdot\EventOutbox\Tests\Support\PublicationStoreContract;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;

abstract class DatabasePublicationStoreTestCase extends PublicationStoreContract
{
    private const string TABLE = 'event_publications_test';

    protected DatabaseConnection $connection;

    private EventOutboxConfig $config;

    abstract protected function createConnection(): DatabaseConnection;

    protected function skipOrFail(string $reason): never
    {
        if (getenv('DB_TESTS_REQUIRED') === '1') {
            self::fail($reason . ' (DB_TESTS_REQUIRED=1 — integration coverage may not be skipped)');
        }

        self::markTestSkipped($reason);
    }

    protected function setting(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected function createStore(EventOutboxConfig $config): PublicationStoreInterface
    {
        try {
            $this->connection = $this->createConnection();
            $this->connection->select('SELECT 1');
        } catch (Throwable $unreachable) {
            $this->skipOrFail('database unreachable: ' . $unreachable->getMessage());
        }

        $this->config = new EventOutboxConfig(self::TABLE, $config->relayBatch, $config->relayIntervalMs, $config->queuedLeaseSeconds, $config->processingLeaseSeconds, $config->backoffSeconds);

        $schema = new OutboxSchema($this->connection, $this->config);
        $schema->drop();
        $schema->install();

        return new DatabasePublicationStore($this->connection, $this->config);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            while ($this->connection->transactionLevel() > 0) {
                $this->connection->rollBack();
            }

            new OutboxSchema($this->connection, $this->config)->drop();
        }
    }

    protected function elapse(int $seconds): void
    {
        foreach ($this->connection->select('SELECT id, available_at, lease_until, created_at, completed_at FROM ' . self::TABLE)->all() as $row) {
            $shifted = [];

            foreach (['available_at', 'lease_until', 'created_at', 'completed_at'] as $column) {
                $value = $row[$column] ?? null;
                $shifted[] = is_string($value)
                    ? new DateTimeImmutable(substr($value, 0, 19), new DateTimeZone('UTC'))->modify("-{$seconds} seconds")->format('Y-m-d H:i:s') . substr($value, 19)
                    : null;
            }

            $this->connection->affectingStatement(
                'UPDATE ' . self::TABLE . ' SET available_at = ?, lease_until = ?, created_at = ?, completed_at = ? WHERE id = ?',
                [...$shifted, $row['id']],
            );
        }
    }

    protected function find(string $id): Publication|null
    {
        $row = $this->connection->selectOne('SELECT * FROM ' . self::TABLE . ' WHERE id = ?', [$id]);

        if ($row === null) {
            return null;
        }

        $text = static fn(string $key): string|null => is_scalar($row[$key] ?? null) ? (string) $row[$key] : null;

        return new Publication(
            id: (string) $text('id'),
            eventId: (string) $text('event_id'),
            eventType: (string) $text('event_type'),
            listener: (string) $text('listener'),
            payload: (string) $text('payload'),
            status: PublicationStatus::from((string) $text('status')),
            attempts: (int) $text('attempts'),
            priority: (int) $text('priority'),
            availableAt: $text('available_at'),
            leaseUntil: $text('lease_until'),
            lastError: $text('last_error'),
            createdAt: $text('created_at'),
            completedAt: $text('completed_at'),
        );
    }

    #[Test]
    public function publicationsRecordedInATransactionThatRollsBackWereNeverRecorded(): void
    {
        try {
            $this->connection->transaction(function (): never {
                $this->recorded('e1', 'SendMail');
                $this->recorded('e1', 'Audit');

                throw new RuntimeException('the business change failed');
            });
        } catch (RuntimeException) {
            self::assertSame([], $this->store->counts());
            self::assertSame([], $this->store->claim(10));
        }
    }

    #[Test]
    public function publicationsRecordedInATransactionThatCommitsAreDue(): void
    {
        $this->connection->transaction(function (): void {
            $this->recorded('e1', 'SendMail');
            $this->recorded('e1', 'Audit');
        });

        self::assertSame(['pending' => 2], $this->store->counts());
        self::assertCount(2, $this->store->claim(10));
    }

    #[Test]
    public function installingAgainKeepsWhatIsThere(): void
    {
        $publication = $this->recorded('e1', 'SendMail');
        $schema = new OutboxSchema($this->connection, $this->config);

        $schema->install();
        $schema->install();

        self::assertTrue($schema->installed());
        self::assertNotNull($this->find($publication->id));
    }

    #[Test]
    public function aPublicationOneStoreClaimedIsNotGivenToAnother(): void
    {
        $this->recorded('e1', 'A');
        $this->recorded('e2', 'A');
        $this->recorded('e3', 'A');
        $rival = new DatabasePublicationStore($this->connection, $this->config);

        $mine = $this->store->claim(2);
        $theirs = $rival->claim(10);

        self::assertCount(2, $mine);
        self::assertCount(1, $theirs);
        self::assertSame([], array_intersect(
            array_map(static fn(Publication $one): string => $one->id, $mine),
            array_map(static fn(Publication $one): string => $one->id, $theirs),
        ));
        self::assertNotNull($rival->start($mine[0]->id));
        self::assertNull($this->store->start($mine[0]->id), 'a publication is started by one worker only');
    }

    #[Test]
    public function aLargePayloadIsKeptWhole(): void
    {
        $payload = (string) json_encode(['html' => str_repeat('<p>نص طويل</p>', 20000)]);
        $publication = $this->recorded('e1', 'SendMail', $payload);

        self::assertSame($payload, $this->find($publication->id)?->payload);
    }
}
