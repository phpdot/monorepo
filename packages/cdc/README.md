# phpdot/cdc

Database changes as events. Something outside the application follows the database's change
log and puts one message per changed row on a queue; this package reads those messages and
tells the listeners of each table, so they can update what depends on the row — an open
screen, a counter, a search index, a cache.

It is **best effort by design**: a change is told once and never retried. What must not be
lost — an email, a payment, revoking access — belongs in
[`phpdot/event-outbox`](https://github.com/phpdot/event-outbox), not here.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Architecture](#architecture)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `phpdot/attribute` | `^0.7` |
| `phpdot/cast` | `^0.7` |
| `phpdot/console` | `^0.7` |
| `phpdot/contracts` | `^0.7` |
| `psr/container` | `^2.0` |
| `symfony/console` | `^8.0` |

A `ChangeSourceInterface` delivers the messages; this package ships none
([`phpdot/rabbitmq`](https://github.com/phpdot/rabbitmq) has one).

## Installation

```bash
composer require phpdot/cdc
```

```bash
php console cdc:drain     # one process, under a supervisor
```

## Usage

### A listener

```php
use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowChanged;

#[OnChange('public.posts', actions: ['insert', 'update'])]
final readonly class TellReadersAboutThePost
{
    public function __invoke(RowChanged $change): void
    {
        // $change->table, ->action, ->record, ->changes, ->committed_at
    }
}
```

A listener hears only the tables it names — repeat the attribute for more than one — and only
the named actions (all three when none is given). `record` is the row after the change (its
key, for a delete); `changes` holds the old values of the columns an update touched, and is
null for anything else.

### Late changes

A change is told however long after its commit it arrives; there is no separate "late" event.
A listener takes the id from the change and reads the row again through its repository (not
found: a tombstone), so what it sends is always the row as it stands, stamped with the row's
own `modified_at`. A page that already holds a newer copy drops the older one.

### The message

One JSON object per changed row:

```json
{"table":"public.posts","action":"insert","record":{"id":"…"},"changes":null,"committed_at":"2026-12-07T19:28:01.123456Z"}
```

| Field | |
|---|---|
| `table` | `schema.table` |
| `action` | `insert`, `update`, `delete` — or `read` for a backfill row, which is skipped |
| `record` | The row after the change; the key columns for a delete |
| `changes` | On an update, the old values of the changed columns; otherwise `null` |
| `committed_at` | When the change was committed, ISO 8601. `RowChanged::$committed_at` carries it as the UTC instant `To::instant()` writes (`2026-12-07T19:28:01.123456Z`), never a date object |

Whatever follows the database is configured to emit this shape. A message that is not this
shape is reported and dropped.

### Batches: one row told once

When the source can hand over batches (`ChangeBatchSourceInterface`, as phpdot/rabbitmq's does), the
drain takes what has already arrived, at most `cdc.batch` messages (500 by default), and folds the
changes of each row (same table, same `record.id`) into one before telling anyone: the newest row,
the action they add up to (an insert then updates is an insert; anything then a delete is a
delete) and, for an update, each changed column's oldest value; a delete after updates keeps those
oldest values too, so a listener still knows where the row was before the batch. A folded change
carries `first_committed_at`, when the oldest of its changes was committed: the old values are the
row as it was just before then. A listener reads the row again
anyway, so a burst (an upload touching one folder hundreds of times) costs one change per row,
not one per write. A batch is never held back to grow: on a quiet line it is one message.

```php
// config/cdc.php
'batch' => 500,
```

### A listener that takes the batch

A listener whose `__invoke` takes `RowsChanged` instead of `RowChanged` hears its table's rows of a
batch at once, folded as above, in one call: for a listener that tells people about a burst, one
message instead of one per row. It is told after the listeners of each change, once per table and
batch, with the rows of the actions it names; a single message is a batch of one. It fails alone,
as any listener does.

```php
#[OnChange('drive.files')]
final readonly class FilesLanded
{
    public function __invoke(RowsChanged $changes): void
    {
        // $changes->table, $changes->changes: list<RowChanged>, each row once
    }
}
```

### What the drain prints

One line per message or folded row: `dispatched`, `backfill, skipped`, `no listener, skipped`,
`told in a batch` (only batch listeners hear it), `failed: …`, or `malformed: …`; a folded row ends
with `(N changes folded)`. Then one line per batch listener told: `<table> N rows together → dispatched`
or `→ failed: …`, its own unit of work (`cdc <table> N rows together`) when traces are on.

A listener that throws costs only itself: the other listeners of the change still hear it, the
failure is logged as `cdc.change_lost` on the `queue` channel, and the next message is taken.

When the container binds `PHPdot\Contracts\Logs\TraceKernelInterface` (`phpdot/logs` does), each
change that is told to a listener is its own unit of work, named `cdc <table> <action>`, with its
own trace: everything its listeners log carries that trace, and it ends in error when a listener
failed. A message nobody is told about opens none.

### Wiring

```php
// config/cdc.php
return [
    'paths' => [dirname(__DIR__) . '/protected/Apps'],
];
```

`ChangeListeners` scans the folders `cdc.paths` names (`CdcConfig`); a listener that names a bare table, an
unknown action, or whose `__invoke` does not take one `RowChanged` or one `RowsChanged` is refused
there, before any message is taken. Listeners are resolved from the container. With no folder
named, `cdc:drain` refuses to start: it would take every change and tell nobody. The scan is a discovery
(`ChangeListenerClasses`, kept as `cdc.listeners`): after `php dot optimize` the provider (`CdcDefinitions`) reads
the listeners from the kept classes, checked the same way, without scanning; `optimize:clear` scans again. The kept
list holds the folders it came from: when config names others (optimize ran under another environment), the boot stops.

## Architecture

```mermaid
graph LR
    DB["Database"] --> FOLLOW["Change follower<br/>(infrastructure)"]
    FOLLOW --> QUEUE["Queue"]
    QUEUE --> SOURCE["ChangeSourceInterface"]
    SOURCE --> DRAIN["cdc:drain<br/><br/>validate · dispatch"]
    DRAIN --> L1["#[OnChange] listeners<br/>of that table"]
```

Order is kept by one consumer: one message at a time, or one batch at a time with each row's changes folded into its newest.

## Testing

```bash
composer check
```

## License

MIT
