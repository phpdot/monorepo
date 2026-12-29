# phpdot/session

Secure session management for PSR-15 applications: pluggable storage handlers (file, Redis, array,
null), one-request flash data, CSRF tokens, and a middleware that starts the session and writes the
cookie around each request. The session implements `PHPdot\Contracts\Session\SessionInterface`, so
consumers depend on the contract, not the implementation.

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
| `phpdot/contracts` | `^0.8` |
| `psr/container` | `^2.0` |
| `psr/http-message` | `^2.0` |
| `psr/http-server-handler` | `^1.0` |
| `psr/http-server-middleware` | `^1.0` |

`ext-redis` is suggested (only for the Redis handler); `phpdot/container` is a dev-only suggestion for
the binding attributes.

## Installation

```bash
composer require phpdot/session
```

## Usage

Three objects and one middleware:

```php
use PHPdot\Session\Handler\FileHandler;
use PHPdot\Session\Middleware\SessionMiddleware;
use PHPdot\Session\SessionConfig;
use PHPdot\Session\SessionManager;

$config  = new SessionConfig(name: 'sid', lifetime: 3600);
$handler = new FileHandler('/tmp/sessions');
$manager = new SessionManager($handler, $config);

// Register SessionMiddleware as global middleware in your PSR-15 pipeline.
```

### Data and flash

```php
$session->set('user_id', 42);
$session->get('user_id');            // 42
$session->get('missing', 'default'); // 'default'
$session->all();

// Flash data lives for exactly one more request:
$session->flash('success', 'Profile updated!');
$session->getFlash('success');       // next request only
$session->keep(['success']);         // extend specific keys
```

An object put in the session (`set` or `flash`) is kept as data: its public properties, without any
promoted one whose constructor parameter is `#[\SensitiveParameter]` (in its own constructor or in any
parent class's), nested objects and arrays of objects the same way. Properties added at run time are
kept; a property never set is left out; an object that holds itself is refused with a
`SessionException`. A backed enum is kept as its value, a date as ISO-8601 with microseconds, a
`JsonSerializable` as what it serializes to. So a refused form can be flashed as its DTO and its
password never reaches the store, and the next request reads arrays under either serializer.

### Reaching the session from the container

`SessionMiddleware` attaches the session to the request, which container-resolved services never see.
`SessionBridgeMiddleware`, placed right after it, copies that session into `SessionScope` — a per-request
holder declared `#[Scoped(inherit: true)]`, so a coroutine started inside the request reads the same session:

```php
use PHPdot\Session\SessionScope;

$scope->session(); // the request's session; throws SessionException when none was set
$scope->current(); // the same session, or null when none was set
```

In a phpdot application the package's provider binds the contract to the holder, so a service asks for
`PHPdot\Contracts\Session\SessionInterface` and receives the request's session, or a `SessionException` when none
was set. The application binds nothing; binding the same id overrides it.

### CSRF and lifecycle

The session issues and verifies CSRF tokens, and supports `invalidate()` (new id, keep data),
`destroy()`, and lifetime expiry — all driven through `SessionManager`.

### Handlers

`FileHandler` (filesystem), `RedisHandler` (ext-redis, TTL-based expiry), `ArrayHandler` (in-memory, for
tests), and `NullHandler` all implement `PHPdot\Contracts\Session\SessionHandlerInterface`; `JsonSerializer`
and `PhpSerializer` handle payload encoding. Any of them is a drop-in.

In a phpdot application `config/session.php` chooses the handler by name, and `SessionDefinitions` binds it:

| `handler` | Kept in | Settings |
|---|---|---|
| `file` (default) | `savePath`, default `{path.base}/storage/sessions` | `savePath` |
| `redis` | the Redis connection `connection` names (null: Redis's default), borrowed per request | `connection`, `prefix` (default `session:`) |
| `array` | one worker's memory, one instance per worker: tests only | — |

Any other name stops the boot naming those allowed; `redis` without phpdot/redis stops it too. There is no
database handler. Only JSON is the serializer (`unserialize` of a stored session is an object-injection risk).

`FileHandler` creates its directory `0700` and session files `0600` — session files hold authenticated
identity, so nothing is ever group- or world-readable. On multi-user hosts prefer a directory owned by the
application user anyway.

## Architecture

`SessionMiddleware` resolves the session for the request through `SessionManager`, which loads and saves
the payload via the configured handler and serializer. On the way out it writes the session cookie
(honouring the `SessionConfig` flags). Flash data and CSRF live in the `Session` value itself.

A session born on the request that ends it with no data, no flash and no CSRF token is neither saved nor sent
a cookie, whatever the response status: a visitor, or a flood of requests, that never needs a session leaves
nothing in the store. A page that renders a form asks for the token, so its session is kept.

When a session is destroyed on the request (`invalidate()`, as on sign-out) and nothing is put in the new one,
the response expires the session cookie. If something is, such as a flash message, the new session is saved and
its cookie replaces the old one.

```mermaid
graph TD
    MW["SessionMiddleware<br/><br/>PSR-15: start on the way in,<br/>write cookie on the way out"]
    MGR["SessionManager<br/><br/>load / persist / regenerate"]
    SESSION["Session → Contracts SessionInterface<br/><br/>data, flash, CSRF"]
    HANDLER["SessionHandlerInterface<br/><br/>File / Redis / Array / Null"]
    SER["SerializerInterface<br/><br/>Json / Php"]

    MW --> MGR
    MGR --> SESSION
    MGR --> HANDLER
    MGR --> SER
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
