<?php

declare(strict_types=1);

/**
 * One change message in, or a batch of them; the listeners of each table told. Every message is
 * settled here and the outcome said in one line: a message is never retried.
 *
 * A batch is folded first: several changes of one row (same table, same id) become one, the newest
 * state with the action it adds up to (an insert then updates is an insert, anything then a delete
 * is a delete) and, for an update, each changed column's oldest value. Listeners read the row again
 * anyway, so telling each change in turn would only repeat the same row.
 *
 * Every change is told as a RowChanged, however long after its commit it arrives: a listener
 * takes the id and reads the row again, so a late change still sends the row as it stands.
 *
 * A listener whose __invoke takes RowsChanged hears each table's folded rows of the batch at once, in
 * one unit of work: a burst it would tell people about row by row becomes one message.
 *
 * A listener that throws costs only itself: the others still hear the change, the failure is
 * logged, and the next message is taken.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

use PHPdot\Cast\To;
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
        $read = $this->read($body);

        if (is_string($read)) {
            return $read;
        }

        return implode("\n", [$this->dispatch($read, 1), ...$this->together([$read])]);
    }

    /**
     * Settles a batch, folding the changes of each row into one, and says what became of each
     * message or row, in commit order of each row's newest change.
     *
     * @param list<string> $bodies The change messages, in commit order
     *
     * @return list<string>
     */
    public function takeAll(array $bodies): array
    {
        $lines = [];
        $rows = [];
        $count = [];

        foreach ($bodies as $at => $body) {
            $read = $this->read($body);

            if (is_string($read)) {
                $lines[] = $read;

                continue;
            }

            $id = $read->record['id'] ?? null;
            $key = is_string($id) || is_int($id) ? $read->table . '|' . $id : "#{$at}";
            $held = $rows[$key] ?? null;
            unset($rows[$key]);
            $rows[$key] = $held === null ? $read : self::fold($held, $read);
            $count[$key] = ($count[$key] ?? 0) + 1;
        }

        foreach ($rows as $key => $change) {
            $lines[] = $this->dispatch($change, $count[$key] ?? 1);
        }

        return [...$lines, ...$this->together(array_values($rows))];
    }

    /**
     * A message read into the change it carries, or the line saying why it is not told.
     */
    private function read(string $body): RowChanged|string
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

        $committedAt = To::instant($committed);

        if ($committedAt === null) {
            return "{$line} → malformed: commit time {$committed}";
        }

        return new RowChanged(
            table: $table,
            action: $action,
            record: $record,
            changes: $action === 'update' ? self::row($message['changes'] ?? null) : null,
            committed_at: $committedAt,
        );
    }

    /**
     * Tells each batch listener the rows of its table it hears, once, and says what became of each telling.
     *
     * @param list<RowChanged> $changes Each row once, in commit order of its newest change
     *
     * @return list<string>
     */
    private function together(array $changes): array
    {
        $byTable = [];

        foreach ($changes as $change) {
            $byTable[$change->table][] = $change;
        }

        $lines = [];
        $traces = $this->container->has(TraceKernelInterface::class) ? $this->container->get(TraceKernelInterface::class) : null;
        $traced = $traces instanceof TraceKernelInterface;

        foreach ($byTable as $table => $ofTable) {
            $listeners = [];

            foreach ($ofTable as $change) {
                foreach ($this->listeners->batchesOf($table, $change->action) as $listener) {
                    $listeners[$listener][] = $change;
                }
            }

            foreach ($listeners as $listener => $heard) {
                $line = "{$table} " . count($heard) . ' ' . (count($heard) === 1 ? 'row' : 'rows') . ' together';
                $tell = fn(): Throwable|null => $this->tellBatch($listener, new RowsChanged($table, $heard), $traced);
                $failed = $traced ? $traces->handle("cdc {$line}", $tell) : $tell();
                $lines[] = $failed === null ? "{$line} → dispatched" : "{$line} → failed: {$failed->getMessage()}";
            }
        }

        return $lines;
    }

    /**
     * Tells one batch listener, failing alone.
     *
     * @param class-string $listener
     */
    private function tellBatch(string $listener, RowsChanged $changes, bool $traced): Throwable|null
    {
        try {
            $handler = $this->container->get($listener);

            if (is_callable($handler)) {
                $handler($changes);
            }

            return null;
        } catch (Throwable $failure) {
            $this->tracer->channel('queue')->error('cdc.change_lost', [
                'table' => $changes->table,
                'action' => 'batch',
                'rows' => count($changes->changes),
                'listener' => $listener,
                'exception' => $failure::class,
                'message' => $failure->getMessage(),
            ]);

            if ($traced) {
                $this->tracer->current()->setStatus('error', $failure->getMessage());
            }

            return $failure;
        }
    }

    /**
     * Tells the listeners of one change, which stands for `$folded` messages.
     */
    private function dispatch(RowChanged $change, int $folded): string
    {
        $line = "{$change->table} {$change->action}";
        $more = $folded > 1 ? " ({$folded} changes folded)" : '';
        $listeners = $this->listeners->of($change->table, $change->action);

        if ($listeners === []) {
            return $this->listeners->batchesOf($change->table, $change->action) === []
                ? "{$line} → no listener, skipped{$more}"
                : "{$line} → told in a batch{$more}";
        }

        $traces = $this->container->has(TraceKernelInterface::class) ? $this->container->get(TraceKernelInterface::class) : null;
        $traced = $traces instanceof TraceKernelInterface;
        $tell = fn(): Throwable|null => $this->tell($listeners, $change, $change->committed_at, $traced);
        $failed = $traced ? $traces->handle("cdc {$line}", $tell) : $tell();

        if ($failed !== null) {
            return "{$line} → failed: {$failed->getMessage()}{$more}";
        }

        return "{$line} → dispatched{$more}";
    }

    /**
     * Two changes of one row as one: the newer row, the action they add up to, and for an update
     * each changed column's oldest value.
     */
    private static function fold(RowChanged $older, RowChanged $newer): RowChanged
    {
        $action = match (true) {
            $newer->action === 'delete' => 'delete',
            $older->action === 'insert' => 'insert',
            default => $newer->action,
        };

        return new RowChanged(
            table: $newer->table,
            action: $action,
            record: $newer->record,
            changes: match (true) {
                $action === 'update' => ($older->changes ?? []) + ($newer->changes ?? []),
                $action === 'delete' && $older->action === 'update' => $older->changes,
                default => null,
            },
            committed_at: $newer->committed_at,
            first_committed_at: $older->first_committed_at ?? $older->committed_at,
        );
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
