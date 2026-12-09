<?php

declare(strict_types=1);

/**
 * One change message in; the listeners of its table told. Every message is settled here and
 * the outcome said in one line: a message is never retried.
 *
 * Every change is told as a RowChanged, however long after its commit it arrives: a listener
 * takes the id and reads the row again, so a late change still sends the row as it stands.
 *
 * A listener that throws costs only itself: the others still hear the change, the failure is
 * logged, and the next message is taken.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

use DateTimeImmutable;
use PHPdot\Contracts\Logs\TraceKernelInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use Psr\Container\ContainerInterface;
use Throwable;

final class Drain
{
    public function __construct(
        private readonly ChangeListeners $listeners,
        private readonly ContainerInterface $container,
        private readonly TracerInterface $tracer,
    ) {}

    /**
     * Tells every listener, each failing alone, and returns the first failure.
     *
     * @param list<class-string> $listeners
     */
    private function tell(array $listeners, RowChanged $change, string $committed, bool $traced): Throwable|null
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
     *
     * @return string
     */
    public function take(string $body): string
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

        $listeners = $this->listeners->of($table, $action);

        if ($listeners === []) {
            return "{$line} → no listener, skipped";
        }

        $change = new RowChanged(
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

        return "{$line} → dispatched";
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
