# phpdot/event

A PSR-14 event dispatcher where the `#[Listener]` attribute *is* the registration — no central config,
no service providers. Listeners are ordered, run synchronously or are recorded to run in the background, and
the listener set is resolved through a repository so it can be persisted and toggled at runtime.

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
| `phpdot/attribute` | `^0.8` |
| `phpdot/console` | `^0.8` |
| `phpdot/contracts` | `^0.8` |
| `psr/clock` | `^1.0` |
| `psr/container` | `^2.0` |
| `psr/event-dispatcher` | `^1.0` |
| `symfony/clock` | `^8.0` |
| `symfony/console` | `^8.0` |

## Installation

```bash
composer require phpdot/event
```

## Usage

### Events and listeners

An event is any class. A handler declares what it handles with `#[Listener]` — the attribute is the
registration:

```php
use PHPdot\Event\Attribute\Listener;

final readonly class UserRegistered
{
    public function __construct(public int $userId, public string $email) {}
}

#[Listener(UserRegistered::class, order: 1)]
final class SendWelcomeEmail
{
    public function __construct(private MailerInterface $mailer) {}

    public function __invoke(UserRegistered $event): void
    {
        $this->mailer->send($event->email, 'Welcome!');
    }
}
```

### Discovery and wiring

The attribute is the whole registration. In a phpdot application the only thing to set is where
the listeners are:

```php
// config/event.php
'paths' => glob(dirname(__DIR__) . '/app/*', GLOB_ONLYDIR) ?: [],
```

The package's provider (`EventDefinitions`) binds `ListenerDiscoveryInterface` to `AttributeListenerDiscovery` over those
directories and the `#[Listener]` classes the installed packages ship (from the manifest: mail's queued mail needs no path), and the `ListenerProvider` the container builds already holds what it found; the
PSR-14 interfaces resolve to it and to `EventDispatcher`. They are loaded when the provider is first asked for; get
`ListenerProvider` from the container as a worker starts to see a wrong listener then and not at the first dispatch.
An `EventSerializerInterface` you bind yourself must be a singleton, as the provider is. Bind either id yourself to find or load
listeners another way. `event:list` prints the discovered surface (event, listener, order, mode),
with `--event <name>` to filter.

Without a container, the same by hand:

```php
use PHPdot\Event\Discovery\AttributeListenerDiscovery;
use PHPdot\Event\ListenerProvider;

$discovery = new AttributeListenerDiscovery([$appPath . '/Listeners', $srcPath]);
$provider = new ListenerProvider();
$provider->load($discovery->discover());
```

Fail-loud when the listeners are loaded: a directory that does not exist, a declared event that is not a class, a priority outside 0-10, an async
listener of an event that is not an `AsyncEventInterface`, a negative delay or fewer than one attempt is a
`ListenerException` naming the listener — never a silent listener that never fires.

### Dispatching

```php
$dispatcher->dispatch(new UserRegistered(userId: 1, email: 'omar@example.com'));
```

Dispatch runs two phases: every sync listener first, in `order` (lowest first), with
`StoppableEventInterface` semantics honored per PSR-14 — then one publication per async listener
is recorded, all together. Propagation stop halts everything after it, async listeners included;
an async listener ordered before the stopper is still recorded. Every dispatch carries a span
(`event.dispatch` on the `queue` channel) with one `event.listener` event per listener.

`LazyDispatcher` is an `EventDispatcherInterface` to hand to services: it asks the
`ListenerProvider` first and resolves the real dispatcher only for an event that has a listener.

### Async listeners

```php
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\Sensitive;

final readonly class PasswordResetRequested implements AsyncEventInterface
{
    public function __construct(
        public Envelope $envelope,
        public string $email,
        #[Sensitive] public string $token,
    ) {}
}

#[Listener(PasswordResetRequested::class, async: true, priority: 10)]
final readonly class SendPasswordResetMail
{
    public function __invoke(PasswordResetRequested $event): void { /* runs in a worker */ }
}
```

A listener marked `async: true` is never run by the dispatcher. The event is serialized once (by
`EventSerializer`, this package's `EventSerializerInterface`) and one `Publication` per async listener is
handed to the bound `PublicationRecorderInterface`. Two packages give one, and a project installs the one it
needs:

| Recorder | Package | What it guarantees |
|---|---|---|
| an outbox store | `phpdot/event-outbox` | recorded **inside the caller's transaction**: commit and the listener will run, with retries; roll back and it never existed. One more row written per listener. |
| a publisher after commit | `phpdot/rabbitmq` (when event-outbox is not installed) | sent to the broker **after the caller's transaction commits**, never when it rolls back; nothing written to the database. A failed listener goes to the dead-letter queue; a publish that fails after the commit is logged and lost. |

| Option | Meaning |
|---|---|
| `priority: 0-10` | Higher is delivered first |
| `delay: 3600` | Seconds to wait before the listener may run (the outbox only) |
| `attempts: 5` | Tries before the publication is failed (default 5; the outbox only) |

- The event must implement `AsyncEventInterface`: it carries an `Envelope`, whose `event_id` with the
  listener's class is what makes the listener run once.
- `Envelope\EnvelopeFactory` is the one `EnvelopeFactoryInterface` (`#[Binds]`, scoped): it seals now, who is
  acting and the trace. Who is acting is `PHPdot\Contracts\Security\CurrentActorInterface`: iam binds it to the
  identity of the request, the console or the worker; without iam it is `system`. Events and queued mail need
  nothing else.
- The event's constructor parameters are its data, and are what is stored. Carry ids, not
  objects. A parameter marked `#[Sensitive]` is encrypted at rest.
- The recorder and the serializer are resolved from the container at dispatch time, so a recorder
  bound per request records on, or waits for, that request's connection.
- A listener that cannot succeed by trying again throws `PermanentFailure`.
- There is **no order** between async listeners. If two effects need an order, one listener
  does both.

When the listeners are loaded into a `ListenerProvider` that has a container, an
async listener with no `PublicationRecorderInterface` or `EventSerializerInterface` bound, or whose
event the serializer cannot store, is a `ListenerException`. At dispatch the same conditions are
an `AsyncDispatchException`, as is a store that fails to record: the caller's transaction rolls
back and nothing is half-published.

## Architecture

`EventDispatcher` asks the `ListenerProvider` for the ordered listeners of an event, resolves each
handler class through the container, and either invokes it synchronously or records a publication
for it. The listener set comes from attribute discovery over `config/event.php`'s `paths` and the installed
packages' `#[Listener]` classes (from the manifest), loaded once per worker. The folder scan is a discovery
(`ListenerClasses`, kept as `event.listeners`): after `php dot optimize` the listeners are read from the kept
classes, still checked one by one, without scanning; `optimize:clear` scans again. The kept list holds the folders
it came from: when config names others (optimize ran under another environment), the boot stops. Under `phpdot/server`
`Bridge\ListenersAtStart` has them loaded as the worker starts, so no request waits for the scan.

```mermaid
graph TD
    EVENT["Event object<br/><br/>any class; StoppableEventInterface halts the chain"]
    DISPATCHER["EventDispatcher<br/><br/>PSR-14: orders, resolves, invokes"]
    PROVIDER["ListenerProvider<br/><br/>ordered listeners for an event"]
    REPO["ListenerDiscoveryInterface<br/><br/>#[Listener] attributes under config paths"]
    SYNC["Synchronous invoke<br/><br/>container-resolved handler"]
    ASYNC["PublicationRecorderInterface<br/><br/>one publication per async listener: an outbox store, or a publisher after commit"]

    EVENT --> DISPATCHER
    DISPATCHER --> PROVIDER
    PROVIDER --> REPO
    DISPATCHER --> SYNC
    DISPATCHER --> ASYNC
```

## Testing

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # All three
```

## License

MIT.

**This repository is a read-only mirror**, generated by CI from
[phpdot/monorepo](https://github.com/phpdot/monorepo). [Pull requests](https://github.com/phpdot/monorepo/pulls)
and [issues](https://github.com/phpdot/monorepo/issues) belong in the monorepo.
