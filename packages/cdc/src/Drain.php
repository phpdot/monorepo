<?php

declare(strict_types=1);

/**
 * One change message in; the listeners of its table told. Every message is settled here and
 * the outcome said in one line: a message is never retried.
 *
 * A change told in time is a RowChanged. One that reached the drain too long after its commit
 * is a RowLate instead, told as its row stands now — so a row told late moments ago is not told
 * again. When the drain falls behind a flood, the same rows change thousands of times; telling
 * each would keep it behind and bury every reader.
 *
 * A listener that throws costs only itself: the others still hear the change, the failure is
 * logged, and the next message is taken.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

use DateTimeImmutable;
use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Contracts\Logs\TraceKernelInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use Psr\Container\ContainerInterface;
use Throwable;

final class Drain
{
    private const int REMEMBERED = 50000;

    /**
     * @var array<string, int> Rows told late, and when
     */
    private array $told = [];

    public function __construct(
        private readonly ChangeListeners $listeners,
        private readonly ContainerInterface $container,
        private readonly TracerInterface $tracer,
        private readonly CdcConfig $config,
    ) {}

    /**
     * Tells every listener, each failing alone, and returns the first failure.
     *
     * @param list<class-string> $listeners
     */
    private function tell(array $listeners, RowChanged|RowLate $change, string $committed, bool $traced): Throwable|null
    {
        $failed = null;

        foreach ($listeners as $listener) {
            try {
                $handler = $this->container->get($listener);

                if (is_callable($handler)) {
                    $handler($change);
                }
            } catch (Throwable $failure) {
                $failed ??= $failure;
                $this->tracer->channel('queue')->error('cdc.change_lost', [
                    'table' => $change->table,
                    'action' => $change->action,
                    'committed_at' => $committed,
                    'listener' => $listener,
                    'exception' => $failure::class,
                    'message' => $failure->getMessage(),
                ]);
            }
        }

        if ($failed !== null && $traced) {
            $this->tracer->current()->setStatus('error', $failed->getMessage());
        }

        return $failed;
    }

    /**
     * Settles one message and says, in a line, what became of it.
     *
     * @param string $body The change message
     * @param DateTimeImmutable $now
     *
     * @return string
     */
    public function take(string $body, DateTimeImmutable $now): string
    {
        $message = json_decode($body, true);

        if (!is_array($message)) {
            return 'malformed: not a change message';
        }

        $table = $message['table'] ?? null;
        $action = $message['action'] ?? null;
        $record = self::row($message['record'] ?? null);
        $committed = $message['committed_at'] ?? null;

        if (!is_string($table) || $table === '' || !is_string($action) || $record === null || !is_string($committed)) {
            return 'malformed: a field is missing';
        }

        $line = "{$table} {$action}";

        if ($action === 'read') {
            return "{$line} → backfill, skipped";
        }

        if ($action !== 'insert' && $action !== 'update' && $action !== 'delete') {
            return "{$line} → malformed: unknown action";
        }

        $committedAt = self::moment($committed);

        if ($committedAt === null) {
            return "{$line} → malformed: commit time {$committed}";
        }

        $age = $now->getTimestamp() - $committedAt->getTimestamp();
        $late = $age > $this->config->staleAfterSeconds;
        $listeners = $this->listeners->of($table, $action, $late);

        if ($listeners === []) {
            return $late ? "{$line} → stale ({$age}s), skipped" : "{$line} → no listener, skipped";
        }

        if ($late && $this->toldMomentsAgo($table . ':' . self::key($record), $now->getTimestamp())) {
            return "{$line} → stale ({$age}s), told moments ago as it stands";
        }

        $change = $late
            ? new RowLate(table: $table, action: $action, record: $record, committed_at: $committedAt)
            : new RowChanged(
                table: $table,
                action: $action,
                record: $record,
                changes: $action === 'update' ? self::row($message['changes'] ?? null) : null,
                committed_at: $committedAt,
            );

        $traces = $this->container->has(TraceKernelInterface::class) ? $this->container->get(TraceKernelInterface::class) : null;
        $traced = $traces instanceof TraceKernelInterface;
        $tell = fn(): Throwable|null => $this->tell($listeners, $change, $committed, $traced);
        $failed = $traced ? $traces->handle("cdc {$line}", $tell) : $tell();

        if ($failed !== null) {
            return "{$line} → failed: {$failed->getMessage()}";
        }

        return $late ? "{$line} → stale, committed {$committed} ({$age}s ago), told as late" : "{$line} → dispatched";
    }

    private function toldMomentsAgo(string $row, int $at): bool
    {
        $since = $at - $this->config->coalesceSeconds;

        if (($this->told[$row] ?? PHP_INT_MIN) > $since) {
            return true;
        }

        if (count($this->told) > self::REMEMBERED) {
            $this->told = array_filter($this->told, static fn(int $when): bool => $when > $since);
        }

        $this->told[$row] = $at;

        return false;
    }

    /**
     * Which row a change is to: its id, or — a row joining two others — the ids it joins.
     *
     * @param array<string, mixed> $record
     */
    private static function key(array $record): string
    {
        if (is_scalar($record['id'] ?? null)) {
            return (string) $record['id'];
        }

        $ids = [];

        foreach ($record as $column => $value) {
            if (str_ends_with($column, '_id') && is_scalar($value)) {
                $ids[$column] = (string) $value;
            }
        }

        ksort($ids);

        return implode('/', $ids);
    }

    private static function moment(string $committed): DateTimeImmutable|null
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $committed) !== 1) {
            return null;
        }

        try {
            return new DateTimeImmutable($committed);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A decoded JSON object as a row, or null when it is not one.
     *
     * @return array<string, mixed>|null
     */
    private static function row(mixed $value): array|null
    {
        if (!is_array($value)) {
            return null;
        }

        $row = [];

        foreach ($value as $column => $cell) {
            $row[(string) $column] = $cell;
        }

        return $row;
    }
}
