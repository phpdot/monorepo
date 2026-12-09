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

A change that reaches the drain more than `staleAfterSeconds` after its commit is not told as
it was: whatever it said may have been overtaken. It becomes a `RowLate`, and only listeners
whose `__invoke` accepts one hear it:

```php
#[OnChange('mail.folders')]
final readonly class TellWhoseFolderCountsChanged
{
    public function __invoke(RowChanged|RowLate $change): void
    {
        // read the row as it stands now and send that
    }
}
```

Accept `RowLate` when the listener keeps somebody's view of a current state — a total, a
count — and can re-read it. A row told late is not told again for `coalesceSeconds`: when a
flood changes the same counter fifty thousand times, its readers are told a handful of times
instead, and the drain catches up.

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
| `committed_at` | When the change was committed, ISO 8601 |

Whatever follows the database is configured to emit this shape. A message that is not this
shape is reported and dropped.

### What the drain prints

One line per message: `dispatched`, `backfill, skipped`, `no listener, skipped`,
`stale, committed … (Ns ago), told as late`, `stale (Ns), told moments ago as it stands`,
`stale (Ns), skipped`, `failed: …`, or `malformed: …`.

A listener that throws costs only itself: the other listeners of the change still hear it, the
failure is logged as `cdc.change_lost` on the `queue` channel, and the next message is taken.

When the container binds `PHPdot\Contracts\Logs\TraceKernelInterface` (`phpdot/logs` does), each
change that is told to a listener is its own unit of work, named `cdc <table> <action>`, with its
own trace: everything its listeners log carries that trace, and it ends in error when a listener
failed. A message nobody is told about opens none.

### Wiring

```php
ChangeListeners::class => singleton(fn () => new ChangeListeners([$path . '/protected/Apps'])),
```

`ChangeListeners` is given the directories to scan; a listener that names a bare table, an
unknown action, or whose `__invoke` does not accept `RowChanged` or `RowLate` is refused
there, before any message is taken. Listeners are resolved from the container.

### Configuration

`config/cdc.php`, all optional:

| Key | Default | Meaning |
|---|---|---|
| `staleAfterSeconds` | `60` | How long after its commit a change is still told as it was |
| `coalesceSeconds` | `15` | How long a row told late stays told |

## Architecture

```mermaid
graph LR
    DB["Database"] --> FOLLOW["Change follower<br/>(infrastructure)"]
    FOLLOW --> QUEUE["Queue"]
    QUEUE --> SOURCE["ChangeSourceInterface"]
    SOURCE --> DRAIN["cdc:drain<br/><br/>validate · late? · coalesce"]
    DRAIN --> L1["#[OnChange] listeners<br/>of that table"]
```

Order is kept by taking one message at a time on one consumer.

## Testing

```bash
composer check
```

## License

MIT
