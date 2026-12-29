# phpdot/cache

PSR-16 cache with pluggable drivers — Redis, File, Array, APCu, Null — and a `remember()`
pattern. Standalone.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Drivers](#drivers)
- [PSR-16 Compliance](#psr-16-compliance)
- [Notes](#notes)
- [Architecture](#architecture)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `phpdot/contracts` | `^0.8` |
| `psr/container` | `^2.0` |
| `psr/simple-cache` | `^3.0` |

`ext-redis` is needed for `RedisDriver` and `ext-apcu` for `ApcuDriver`; both are suggestions.

## Installation

```bash
composer require phpdot/cache
```

## Usage

### Basic

```php
use PHPdot\Cache\Store;
use PHPdot\Cache\Driver\RedisDriver;

$cache = new Store(new RedisDriver(fn(): \Redis => $redis, prefix: 'app:'));

$cache->set('user:1', $userData, 3600);
$user = $cache->get('user:1');
$cache->delete('user:1');
$cache->has('user:1'); // false
```

### Remember pattern

```php
$user = $cache->remember('user:1', 3600, function () use ($db) {
    return $db->table('users')->find(1);
});
// First call: queries DB, caches result
// Subsequent calls: returns from cache

$config = $cache->rememberForever('app:config', fn() => loadConfig());
```

### Swap backends

```php
$cache = new Store(new RedisDriver(fn(): \Redis => $redis, prefix: 'app:'));
$cache = new Store(new FileDriver('/var/cache/app'));
$cache = new Store(new ArrayDriver());
$cache = new Store(new ApcuDriver(prefix: 'app:'));
$cache = new Store(new NullDriver());
// Same API, different backend
```

`RedisDriver` and `ApcuDriver` need a prefix and `FileDriver` a directory: `clear()` removes what sits under
it and nothing else, and an empty one throws `InvalidNamespaceException`.

### Stored as JSON, optionally signed

`RedisDriver` and `FileDriver` store JSON, and read back only JSON: scalars, null and arrays. Anything else
found in the store, such as PHP-serialized data, is a miss, so nobody who can write to Redis or to the cache
directory can make the application build an object. Cache data, not objects: an object is stored as the plain
data it exposes and comes back as an array, and a value JSON cannot hold (a binary string) makes `set()`
return `false`.

Give a driver a signer and every value is signed for the key it is kept under:

```php
use PHPdot\Contracts\Crypt\SignerInterface;

$cache = new Store(new RedisDriver(fn(): \Redis => $redis, prefix: 'app:cache:', signer: $signer));  // SignerInterface
$cache = new Store(new FileDriver('/var/cache/app', signer: $signer));
```

A value that is unsigned, signed with another key, or copied from another key or prefix is then a miss, so
someone who can write to the store cannot change what the application reads.

Give `RedisDriver` a client whose own serializer is off (`Redis::OPT_SERIALIZER`, off by default): with it
on, phpredis unserializes a value before the driver sees it.

### Batch operations

```php
$cache->setMultiple([
    'user:1' => $user1,
    'user:2' => $user2,
], ttl: 3600);

$users = $cache->getMultiple(['user:1', 'user:2', 'user:3'], default: null);
$cache->deleteMultiple(['user:1', 'user:2']);
```

### LRU eviction (ArrayDriver)

```php
$cache = new Store(new ArrayDriver(maxItems: 1000));
// Evicts least recently used entry when full
```

### Custom driver

```php
use PHPdot\Cache\DriverInterface;

final class MongoDriver implements DriverInterface
{
    // Implement 8 methods: get, set, delete, clear, has,
    // getMultiple, setMultiple, deleteMultiple
}

$cache = new Store(new MongoDriver($collection));
```

## Drivers

| Driver | Backend | Serialization | Shared | Use case |
|--------|---------|---------------|--------|----------|
| `RedisDriver` | ext-redis | JSON, optionally signed | Yes | Production, distributed |
| `FileDriver` | Filesystem | JSON, optionally signed | Yes (disk) | Single server, no Redis |
| `ArrayDriver` | PHP array | None | No (per-worker) | Testing, short-lived |
| `ApcuDriver` | ext-apcu | None (SHM) | Yes (per-server) | Single server, fast reads |
| `NullDriver` | None | None | N/A | Testing, disabled cache |

## Named stores (in a phpdot application)

`config/cache.php` names its stores and which is the default, as Laravel's `cache.stores`. The package's
defaults need nothing outside: `array`, `file` (`{path.base}/storage/cache/data`) and `null`, default `file`.

```php
return [
    'default' => 'redis',
    'stores' => [
        'array' => ['driver' => 'array'],
        'file'  => ['driver' => 'file', 'path' => '{path.base}/storage/cache/data'],
        'redis' => ['driver' => 'redis', 'connection' => null, 'prefix' => 'cache:'],  // null: Redis's default connection
        'null'  => ['driver' => 'null'],
    ],
];
```

`CacheDefinitions` makes every store `cache.<name>` (one `Store` per worker); the default is also
`StoreInterface` and PSR-16's `CacheInterface`. A feature that keeps data names its store in its own config and
resolves `CacheConfig::id($name)`. A Redis store borrows the coroutine's pooled connection on every call, so the
store stays one per worker. A file or Redis store signs every value when the application binds
`SignerInterface` (phpdot/crypto does). The boot stops on a default that names no store, an unknown driver (naming
the drivers allowed), a missing `path` or `prefix`, or a driver whose package or extension is not installed.

## PSR-16 Compliance

Store implements `Psr\SimpleCache\CacheInterface`:
- Key validation: rejects `{}()/\@:` characters and empty strings
- TTL normalization: accepts `int`, `DateInterval`, or `null`
- Negative TTL treated as expired
- Throws `PHPdot\Cache\Exception\InvalidArgumentException` for invalid keys

## Notes

**`remember()` and null values:** PSR-16 cannot distinguish between "key not found" and "key stores null". If a `remember()` callback returns `null`, the callback will run on every call. Use `false` or a sentinel value instead of `null` for cacheable "empty" results.

## Architecture

```mermaid
graph TD
    S[Store] -->|PSR-16| DI[DriverInterface]
    S -->|remember / rememberForever| DI

    DI --> RD[RedisDriver]
    DI --> FD[FileDriver]
    DI --> AD[ArrayDriver]
    DI --> APD[ApcuDriver]
    DI --> ND[NullDriver]
    DI --> CD[Custom Driver]

    RD -->|serialize| SER[Serializer]
    FD -->|serialize| SER

    style S fill:#2d3748,color:#fff
    style DI fill:#4a5568,color:#fff
    style RD fill:#718096,color:#fff
    style FD fill:#718096,color:#fff
    style AD fill:#718096,color:#fff
    style APD fill:#718096,color:#fff
    style ND fill:#718096,color:#fff
    style CD fill:#718096,color:#fff
    style SER fill:#718096,color:#fff
```

## Testing

The package is standalone-testable:

```bash
composer install
composer test        # PHPUnit (driver tests skip when ext-redis/ext-apcu are absent)
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # All three
```

## License

MIT.

**This repository is a read-only mirror**, generated by CI from
[phpdot/monorepo](https://github.com/phpdot/monorepo). [Pull requests](https://github.com/phpdot/monorepo/pulls)
and [issues](https://github.com/phpdot/monorepo/issues) belong in the monorepo.
