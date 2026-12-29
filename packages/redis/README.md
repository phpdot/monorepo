# phpdot/redis

A coroutine-safe Redis client wrapping [ext-redis](https://github.com/phpredis/phpredis) (phpredis). It
adds automatic reconnection with exponential backoff, translates driver errors into typed exceptions,
and ships a connector so [phpdot/pool](https://github.com/phpdot/pool) can hold and recycle connections.
Inside a coroutine every command takes a pooled connection, is answered, and gives it back, so nobody keeps Redis
while waiting for something else.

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
| `ext-redis` | `~6.3.0 \|\| ~6.4.0` |
| `phpdot/contracts` | `^0.9` |
| `psr/container` | `^2.0` |

`ext-redis` is held to these two minor versions because `LentClient` overrides every method their `\Redis` has.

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

### One connection for each command

Inside a coroutine, what the container gives as `RedisConnection` owns no socket. Its `getClient()` is a `\Redis` that
may be kept for the whole request: each command borrows one of the pool's connections, runs, and gives it back.
Somebody who holds Redis while waiting for a database connection, and somebody who holds the database while waiting
for Redis, can therefore not come about, however many there are of either. Outside a coroutine (a console command)
the entry is one connection of its own, closed with its context.

```php
$redis = $connection->getClient();
$redis->get('a');                       // borrowed, answered, given back

$redis->multi();                        // nothing is borrowed yet
$redis->incr('n');
$redis->expire('n', 60);
[$count] = $redis->exec();              // sent together, on one connection
```

`multi()` and `pipeline()` collect their commands here and send them at `exec()`; they are the coroutine's that opened
them. A command whose answer cannot wait is refused between the two with a `LentConnectionException` that names it:
`scan` and the other cursors, and those whose signature in ext-redis has no room for a queued answer (`xack`,
`pexpire`, `sAddArray`, `geosearch`, the `sortAsc` family, `rawcommand`, `client`). Inside `together()` all of them
queue as ext-redis has it.

A command that waits on the server (`blPop`, `bzPopMin`, `xRead` with `BLOCK`) holds its connection of the pool for as
long as it waits: many at once need a pool made for them, or connections of their own.

What only means something on one connection is one act, in one closure:

```php
$connection->together(static function (\Redis $redis): mixed {
    $redis->watch('stock');
    $left = (int) $redis->get('stock');

    return $redis->multi()->set('stock', $left - 1)->exec();
});
```

The connection is held from the first command to the last, so **the closure waits for nothing else**: no query, no
file, no other pool. Asking the same entry for a second connection inside it throws; another named connection has a pool
of its own, and waiting for it here is as wrong and is not noticed. Called outside `together()`, a `watch()`,
`select()`, `setOption()`, `auth()`, `subscribe()`, `wait()` and the like throw a `LentConnectionException` that names
it: on a connection given back at once they would do nothing for the caller, or something to the next one. A
subscription parks its connection for good, so it is made with `new RedisConnection(...)`, never taken from the pool.

### Pooling

`RedisConnector` adapts a `RedisConnection` to `phpdot/pool`'s `ConnectorInterface`, so a pool can build,
health-check, clean, and recycle connections:

```php
use PHPdot\Redis\RedisConnector;

$connector = new RedisConnector(new RedisConfig(host: '127.0.0.1'));
// hand $connector to a phpdot/pool Pool — connect() opens, isAlive() pings, reset() cleans, close() tears down
```

The pool runs `reset()` on every connection it takes back, whatever its `validateOnReturn` says. One that only
answered plain commands was left as it was found, and nothing is asked of the server. One whose client somebody had
(`together()`, `rawcommand()`, `client()`, or `getClient()` of a connection borrowed from a pool directly) is cleaned:
the client's options (prefix, serializer, compression, timeouts, retries) are put back, and `RESET` makes the server
forget the rest (an open MULTI, a WATCH, a name, another database), after which the connection signs in and selects its
database again. Where `RESET` is refused (a server before 6.2, a user whose rules leave it out), `UNWATCH` and `SELECT`
do what they can. A connection that cannot be cleaned, or whose command was cut off, is marked lost and the pool closes
it; a server that did not answer once is not asked again.

## Architecture

`RedisConnection` owns one ext-redis `\Redis` client and drives its lifecycle — connecting with backoff,
pinging for liveness, and translating `RedisException`s into the package's typed hierarchy. `RedisConnection::lent()`
makes one that owns none: its `LentClient` runs each command through the `Lender`, the only place that borrows and
gives back.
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
