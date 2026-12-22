# phpdot/event-outbox

Reliable background listeners for [`phpdot/event`](https://github.com/phpdot/event). A listener marked `async: true` is
recorded as a **publication** in the same database transaction as the change that caused it, and
run afterwards by a worker — once, with retries, and with a record of what happened.

It solves the dual write: publishing to a queue inside a transaction sends an email about
something that rolled back, or loses the email when the queue is down. Here the database is
written first, always, and the queue only carries an id.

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
| `ext-mbstring` | `*` |
| `phpdot/console` | `^0.7` |
| `phpdot/contracts` | `^0.7` |
| `phpdot/database` | `^0.7` |
| `phpdot/event` | `^0.7` |
| `psr/container` | `^2.0` |
| `symfony/console` | `^8.0` |

A `PublicationTransportInterface` carries the ids from the relay to the workers; this package
ships none, and `phpdot/rabbitmq` binds one once it is installed. A `CipherInterface` is needed only for events with `#[Sensitive]` parameters.

## Installation

```bash
composer require phpdot/event-outbox
```

```bash
php console events:migration   # writes the migration for the publications table into database/migrations, once
php console database:migrate
php console events:relay --watch   # one process, under a supervisor
php console events:work        # as many processes as needed, under a supervisor
```

The package never touches the database: it creates no table and runs no migration. `events:migration` writes the
migration for the table the `table` setting names (`event_publications`; `outbox.event_publications` puts it in a
schema) into the project's `database/migrations/<year>/<month>/`. Run again, it finds the migration by its name
(`events_wait_in_an_outbox`) and writes nothing. The file is the project's from then on (schema, roles, grants, row
level security); keep `table` naming the same table.

## Usage

### An event and its listener

```php
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\Sensitive;
use PHPdot\Event\Attribute\Listener;

final readonly class PasswordResetRequested implements AsyncEventInterface
{
    public function __construct(
        public Envelope $envelope,
        public string $email,
        #[Sensitive] public string $token,
    ) {}
}

$db->transaction(function () use ($user, $token, $events, $envelopes): void {
    $resets->store($user, $token);
    $events->dispatch(new PasswordResetRequested($envelopes->seal(), $user->email, $token));
});

#[Listener(PasswordResetRequested::class, async: true, priority: 10)]
final readonly class SendPasswordResetMail
{
    public function __invoke(PasswordResetRequested $event): void { /* in a worker, after the commit */ }
}
```

`$envelopes` is a `PHPdot\Contracts\Event\EnvelopeFactoryInterface`: it seals the envelope from
the run the event is raised in — now, who is running, the trace — so neither is passed by hand.
`phpdot/iam` binds one; `Envelope::seal()` remains for code that has no factory.


Nothing else is written. If the transaction rolls back, the listener never runs. If the queue is
down, the publication waits. If the listener throws, it is tried again later.

### What a publication goes through

```
pending → queued → processing → completed
                       │
                       ├─ failed attempt → pending, after a wait (1m, 5m, 30m, 2h, 12h)
                       └─ attempts spent, or PermanentFailure → failed → events:retry → pending
```

- `events:relay` claims what is due, marks it `queued`, and publishes **only its id**.
- `events:work` starts it (`processing`, attempts + 1), rebuilds the event, calls the listener,
  and records the result. The decision is always in the database, so the transport has nothing
  to retry.
- A relay that was killed, a message the queue lost, a worker that died: each leaves a lease
  that runs out, after which the publication is claimed again.
- A listener runs **at least once**. If it succeeds and recording that fails, it runs again
  when the lease runs out — make listeners safe to repeat.
- There is **no order** between the listeners of one event.

Listener options — `priority`, `delay`, `attempts` — are on `#[Listener]` in `phpdot/event`. A
listener that cannot succeed by trying again throws `PHPdot\Contracts\Event\PermanentFailure`.

### What an event may carry

The event is stored as JSON and rebuilt **through its constructor**, by parameter name (`phpdot/event`'s
`EventSerializer`, the same one the broker path uses). Each
constructor parameter must be a public property of the same name and one of: `string`, `int`,
`float`, `bool`, `array` (of those, nested), a backed enum, `Envelope`, `DateTimeImmutable` —
nullable or not. Carry ids, not objects.

- A parameter added later with a default keeps older publications readable; a stored field the
  event no longer has is ignored.
- Nothing but the named event and its envelope is ever built, and a stored value of the wrong
  type is refused.
- A `#[Sensitive]` parameter (a `string`) is encrypted with the bound `CipherInterface` before it
  is stored. Without a cipher such an event is refused when the listeners are loaded — never stored in the clear.
- The payload is cleared when the publication completes; the row stays as the record.

### Commands

| Command | Does |
|---|---|
| `events:migration` | Writes the migration for the publications table into the project, once |
| `events:relay [--watch] [--interval=ms]` | Hands due publications to the transport: one pass, or pass after pass with `--watch` |
| `events:work` | Runs listeners as ids are delivered |
| `events:failed [--limit=50]` | Lists failed publications with their last error |
| `events:retry <id>` / `--all` | Makes failed publications pending again |
| `events:prune [--days=N]` | Deletes completed publications older than that; `pruneDays` from the config when not given |
| `events:monitor` | Counts by status; exits 1 when any failed or is stuck |

Both are schedulable with phpdot/scheduler: `#[Scheduled]` gives `events.prune` daily at 03:57 UTC and
`events.monitor` every five minutes, and `scheduler:sync` makes those schedules where none is stored. The prune's
schedule passes no `--days`, so the days kept follow the config. A failed or stuck publication makes the monitor's
run fail, so it shows wherever the scheduler's failed runs are watched (`scheduler:monitor`). A timing moved with
`scheduler:define` stays as it is.

### Configuration

`config/event-outbox.php`, all optional:

| Key | Default | Meaning |
|---|---|---|
| `table` | `event_publications` | The table, optionally `schema.table` |
| `relayBatch` | `100` | Publications claimed per relay pass |
| `relayIntervalMs` | `1000` | Pause between relay passes |
| `queuedLeaseSeconds` | `60` | How long a queued publication waits for a worker before it is queued again |
| `processingLeaseSeconds` | `300` | How long a listener may run before the run is taken as lost |
| `backoffSeconds` | `[60, 300, 1800, 7200, 43200]` | Wait before each new attempt; the last value repeats |
| `store` | `database` | Where publications are kept: `database` (in the caller's transaction) or `memory` (tests) |
| `connection` | `null` | The database connection the store writes on, by name; `null` is the database's default |
| `pruneDays` | `30` | Days completed publications are kept before `events:prune` deletes them |

The package's provider (`EventOutboxDefinitions`) binds the store, which is also the dispatcher's
`PublicationRecorderInterface` (so with this package installed, events go through the outbox), by that name and the relay over the
`PublicationTransportInterface` another package gives (`phpdot/rabbitmq`'s). Without one, the relay stops naming
what is missing.

A listener that can run longer than `processingLeaseSeconds` will be started a second time
while the first is still running: raise the lease above the slowest listener.

### Before each listener

Each listener runs as whoever caused the event and under the event's trace, when the container
binds the two contracts that do it (both optional):

- `PHPdot\Contracts\Security\ActorRunnerInterface` — the listener runs as the envelope's
  `actor_id`, and the worker's own identity is back afterwards, whether the listener returned or
  threw. An event with no actor runs as whatever the worker itself runs as. An actor that names
  nobody is a failed attempt; the listener does not run. `phpdot/iam` binds one, and keeps
  the actor per coroutine, so listeners may overlap in one worker.
- `PHPdot\Contracts\Logs\TraceKernelInterface` — the listener runs in its own unit of work named
  after the listener, continuing the envelope's `traceparent` (a new trace when it is empty).
  A failure is recorded inside that trace. `phpdot/logs` binds one.

`Worker` also takes an optional `Closure(Envelope): void` that runs before the listener, inside
both — the place to tell the database who the event's actor is, for example. It opens no
transaction of its own.

### Testing an application

`Store\InMemoryPublicationStore` keeps the same rules in memory, with `advance($seconds)` to move
its clock and `all()` / `find($id)` to see what was recorded.

```php
$store = new InMemoryPublicationStore();
// or 'store' => 'memory' in config/event-outbox.php; dispatch, then:
self::assertSame(SendPasswordResetMail::class, $store->all()[0]->listener);
```

## Architecture

```mermaid
graph TD
    REQ["Request<br/><br/>transaction { business rows + dispatch }"]
    STORE["DatabasePublicationStore<br/><br/>one row per listener per event"]
    RELAY["events:relay<br/><br/>claim due rows → publish id"]
    TRANSPORT["PublicationTransportInterface<br/><br/>carries the id only"]
    WORKER["events:work<br/><br/>start → rebuild event → listener → record"]

    REQ -->|"record(), same connection"| STORE
    RELAY -->|"claim()"| STORE
    RELAY --> TRANSPORT
    TRANSPORT --> WORKER
    WORKER -->|"start / complete / fail"| STORE
```

Claiming is a plain conditional `UPDATE` with a lease, and every time comes from the database's
own clock, so it behaves the same on MySQL, PostgreSQL and SQLite and is safe with several relays
and workers.

## Testing

```bash
composer check
```

The store's tests run against SQLite always, and against MySQL and PostgreSQL when reachable
(`MYSQL_*`, `PG_*` environment variables; `DB_TESTS_REQUIRED=1` turns a skip into a failure).

## License

MIT
