# phpdot/redis

A coroutine-safe Redis client wrapping [ext-redis](https://github.com/phpredis/phpredis) (phpredis). It
adds automatic reconnection with exponential backoff, translates driver errors into typed exceptions,
and ships a connector so [phpdot/pool](https://github.com/phpdot/pool) can hold and recycle connections.
One `\Redis` client lives per connection, so a pool gives each Swoole coroutine its own.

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
| `ext-redis` | `^6.0` |
| `phpdot/contracts` | `^0.7` |

`phpdot/container` and `phpdot/pool` are suggestions: in a phpdot application the definitions provider
pools every named connection, and without phpdot/pool the boot stops (a connection per request is never
chosen silently). Standalone, `RedisConnection` works with `new`.

## Installation

```bash
composer require phpdot/redis
```

## Usage

### Connecting

```php
use PHPdot\Redis\Config\RedisConfig;
use PHPdot\Redis\RedisConnection;

$connection = new RedisConnection(new RedisConfig(
    host: '127.0.0.1',
    port: 6379,
    password: 'secret',
    database: 0,
));

$connection->connect();

// Reach the underlying ext-redis \Redis client for commands
$connection->getClient()->set('hello', 'world');
$connection->getClient()->get('hello'); // 'world'

$connection->close();
```

`RedisConfig` is an immutable value object carrying every ext-redis connection option — host/port or a
Unix socket `path`, `username`/`password` (ACL or legacy AUTH), `database`, TLS with stream SSL options,
timeouts, and `maxRetries` for the backoff.

### Resilience

`connect()` retries with exponential backoff (100ms, 200ms, 400ms, …) up to `maxRetries` before throwing
a `ConnectionException`. Authentication failures throw an `AuthenticationException` immediately — retrying
bad credentials never helps. Both extend the package's `RedisException` base.

### Named connections (in a phpdot application)

`config/redis.php` names its connections, each its own pool, and which is the default:

```php
return [
    'default' => 'default',
    'connections' => [
        'default'  => ['host' => env('REDIS_HOST'), 'port' => env('REDIS_PORT'), 'password' => env('REDIS_PASSWORD')],
        'sessions' => ['host' => env('REDIS_SESSIONS_HOST'), 'port' => 6379, 'pool' => ['maxConnections' => 20]],
    ],
];
```

Each connection resolves as `redis.<name>`; the default is also `RedisConnection` itself. A feature that uses
Redis (cache stores, sessions, realtime) names its connection in its own config, so moving it to its own server is a
change of that block. `RedisConnectionsConfig::id($name)` gives the id (null: the default); a feature's provider
asks `$redis->idOf($name, 'config/<feature>.php')`, which stops the boot when the name is not defined. An unknown key or a
value of the wrong type stops the boot naming the connection.

### Pooling

`RedisConnector` adapts a `RedisConnection` to `phpdot/pool`'s `ConnectorInterface`, so a pool can build,
health-check, clean, and recycle connections:

```php
use PHPdot\Redis\RedisConnector;

$connector = new RedisConnector(new RedisConfig(host: '127.0.0.1'));
// hand $connector to a phpdot/pool Pool — connect() opens, isAlive() pings, reset() cleans, close() tears down
```

The pool runs `reset()` on every connection it takes back, whatever its `validateOnReturn` says: a MULTI the
borrower left open is discarded and the configured database selected again, so the next borrower's commands never
join an orphaned transaction or land in another keyspace. A connection that cannot be cleaned is marked lost and
the pool closes it. Other state a borrower can leave is not cleared: a `WATCH` without `MULTI`, and client options
set with `setOption()` (prefix, serializer).

## Architecture

`RedisConnection` owns one ext-redis `\Redis` client and drives its lifecycle — connecting with backoff,
pinging for liveness, and translating `RedisException`s into the package's typed hierarchy.
`RedisConnector` is the thin bridge to `phpdot/pool`, so the connection type stays pool-agnostic.

```mermaid
graph TD
    APP["Application / phpdot/pool"]
    CONNECTOR["RedisConnector<br/><br/>Contracts Pool ConnectorInterface:<br/>connect / isAlive / reset / close"]
    CONN["RedisConnection<br/><br/>lifecycle, backoff reconnect,<br/>exception translation"]
    CONFIG["RedisConfig<br/><br/>one connection's settings<br/>(a block of #[Config('redis')] connections)"]
    EXT["ext-redis \\Redis<br/><br/>the phpredis client"]

    APP --> CONNECTOR
    CONNECTOR --> CONN
    CONFIG --> CONN
    CONN --> EXT
```

## Testing

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # All three
```

The unit suite covers the disconnected-state contract with no server. The integration suite connects to
a live Redis at `127.0.0.1:6379` and **skips automatically when none is reachable**.

## License

MIT.

**This repository is a read-only mirror**, generated by CI from
[phpdot/monorepo](https://github.com/phpdot/monorepo). [Pull requests](https://github.com/phpdot/monorepo/pulls)
and [issues](https://github.com/phpdot/monorepo/issues) belong in the monorepo.
