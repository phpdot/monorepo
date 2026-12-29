# phpdot/rate-limit

A fixed-window rate limiter. A use is **counted before it is judged**, so a burst cannot slip
past the limit, and counting is one atomic step in the store, so two servers never both see
"one left". It knows nothing about HTTP or sockets — only a name, a limit and a window.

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

The store shared by every server needs [`phpdot/redis`](https://github.com/phpdot/redis).

## Installation

```bash
composer require phpdot/rate-limit
```

## Usage

```php
use PHPdot\RateLimit\ClientKey;
use PHPdot\RateLimit\RateLimiter;

$name = 'signup:' . ClientKey::of($ip);

if (!$limiter->spend($name, most: 5, seconds: 3600)) {
    $minutes = intdiv($limiter->left($name), 60);   // "try again in … minutes"
}

$limiter->refund($name);   // give the attempt back: the password turned out right
$limiter->used($name);     // uses counted in this window
$limiter->clear($name);
```

The window starts at the first use and ends `seconds` later; a later use never moves it.

### The client key

`ClientKey::of($ip)` is what a limit is kept by: an IPv4 address as it is, an IPv6 address by
its whole `/64` — someone rotating addresses inside one block gains nothing — and an
IPv4-mapped IPv6 address as its IPv4 address. Anything that is not an address is `unknown`,
one client for all of them.

### HTTP middleware

```php
// config/rate-limit.php
return [
    'prefix' => 'app:rate',
    'routes' => [
        'account.username_check' => ['most' => 60, 'seconds' => 60],
    ],
    'paths'  => [
        '/signin/passkey' => ['most' => 30, 'seconds' => 60],
        '/oauth/'         => ['most' => 20, 'seconds' => 60],
    ],
];
```

`Http\RateLimitMiddleware` holds each client to the limit of the matched route's name when
`routes` names it (read from `CurrentRouteNameInterface`, which a router binds), otherwise to
the limit of the longest configured prefix of the request's path. Over it, it throws `TooManyRequests`, which an error handler answers as
**429** with `Retry-After` — the middleware builds no response of its own. The client is the
address the request resolved behind its trusted proxies when the request can say so (an `ip()`
method), the connected peer otherwise; only a hash of its key is kept in the store.

Put it where the paths cost something and ask for nothing first.

| Key | Default | Meaning |
|---|---|---|
| `prefix` | `rate` | Prefix of every counter. Two applications on one store must differ |
| `routes` | `[]` | Route name → `most` requests per `seconds`, per client; chosen before any path |
| `paths` | `[]` | Path prefix → `most` requests per `seconds`, per client |
| `store` | `memory` | `memory` (one worker) or `redis` (every server); any other name stops the boot |
| `connection` | `null` | The Redis connection the `redis` store counts on; null for Redis's default |

### Stores

| `store` | Class | For |
|---|---|---|
| `redis` | `Store\RedisLimitStore` | Production: one script per count, one per refund, shared by every server |
| `memory` | `Store\MemoryLimitStore` | Tests, or one process. Workers do not share it |

`RateLimitDefinitions` binds `Contract\LimitStoreInterface` to the store the config names; `redis` without
phpdot/redis stops the boot.

Another store implements `Contract\LimitStoreInterface`; each of its methods must be one step.

## Architecture

A limit that fires on every frame of one connection — a typing notice, frames in flight —
does not belong here: it would cost a round trip to the store each time for something that
lives on one worker. Keep those in the worker's memory, and use this package for what must
hold across servers: thirty posts a minute for one user, five sign-ups an hour for one
address.

## Testing

```bash
composer check
```

The Redis store's tests run against a real server (`REDIS_HOST`, `REDIS_PORT`) and are skipped
when none answers.

## License

MIT
