# phpdot/mongodb

A resilient MongoDB client built on the official [`mongodb/mongodb`](https://www.mongodb.com/docs/php-library/current/)
library and `ext-mongodb`. It adds fluent CRUD builders, a `Document` object over raw BSON, a typed
exception hierarchy translated from driver errors and optional query logging. Under Swoole it blocks the worker:
one client per worker, never pooled (see "Under Swoole: blocking").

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
| `ext-mongodb` | `^1.19 \|\| ^2.1` |
| `mongodb/mongodb` | `^1.19 \|\| ^2.1` |
| `phpdot/contracts` | `^0.9` |

`phpdot/container` is a dev-only suggestion — the `#[Config('mongodb')]` attribute on `MongoConfig` is
inert until a phpdot application reflects it.

The `^1.19` pairing is deliberate, not legacy drift: ext-mongodb 1.19.x is the last driver
generation that speaks wire protocol 6 (MongoDB 3.6), so it is the only way to reach 3.6
servers from modern PHP. Every API here works on both pairings, with three exceptions:

- `Collection::aggregate()` accepts `MongoDB\Builder\Pipeline` objects only on the 2.x
  pairing — array pipelines work on both.
- `Database::transaction()` needs a replica set of MongoDB 4.0 or later. The driver refuses to
  start a transaction on an older server.
- `find()->allowDiskUse()` needs a server of MongoDB 4.4 or later. An older one does not know
  the option on a find and refuses the query.

The package is tested on both: 2.x against MongoDB 8, and 1.19 against MongoDB 3.6.

Composer refuses the 1.19 library because of two security advisories that no release able to
reach MongoDB 3.6 fixes: `PKSA-61k5-cqr9-b8b4` (names of databases and collections) and
`PKSA-y93m-jgy6-r9ns` (GridFS file ids). A project that needs that server accepts them in its
own `composer.json`, under `config.policy.advisories.ignore-id`, and never builds such a name
or id from unchecked input.

## Installation

```bash
composer require phpdot/mongodb
```

## Usage

### Connecting and CRUD

```php
use PHPdot\MongoDB\MongoConnection;
use PHPdot\MongoDB\Config\MongoConfig;
use PHPdot\MongoDB\Database\Database;

$connection = new MongoConnection(new MongoConfig(
    hosts: 'localhost',
    database: 'myapp',
));
$connection->connect();

$users = (new Database($connection))->collection('users');

$users->insertOne(['name' => 'Omar', 'email' => 'omar@example.com']);

$user = $users->findOne(['email' => 'omar@example.com']);
echo $user->name; // 'Omar' — a Document with field access
```

### Fluent queries

Find, update, and delete each have a fluent builder:

```php
$active = $users->find()
    ->filter(['status' => 'active'])
    ->sort(['created_at' => -1])
    ->limit(10)
    ->execute();

foreach ($active as $doc) {
    echo $doc->name;
}

$users->update()
    ->filter(['status' => 'pending'])
    ->set(['status' => 'active'])
    ->execute();

$users->delete()->filter(['status' => 'banned'])->execute();
```

`find()->windowPaginate()` walks a list from a document the reader already holds — `before`, `after` or
`around` its `_id` — and answers a `WindowPaginator` (phpdot/contracts): the documents in reading order, at
most `perPage`, with `more_before` and `more_after`. The list is ordered by `sort` and then by `_id`; the walk
is bounded by the cursor document's own typed values. The cursor document of `before`/`after` must be in the
list: one that is deleted, filtered out or another tenant's throws the same `InvalidCursorException` in every
case (unless `sort` is `_id`); catch it and reload the list from its start, or `around` a document the reader
can see. Keep one BSON type in the `sort` field: the walk compares within a type, so a document holding
another type there is passed over. Index `{sort: 1, _id: 1}` for any `sort` but `_id`.

```php
$window = $messages->find()->filter(['space_id' => $spaceId])->windowPaginate(perPage: 50, before: $oldestShownId);
```

### Documents

`findOne()` and cursors yield `Document` objects — field access, dot-path reads, type conversions, and
`ArrayAccess`/`JsonSerializable`, over the raw BSON the driver returns.

### Resilience and exceptions

`connect()` retries with exponential backoff up to `maxRetries`. Driver errors are translated into a
typed hierarchy — `AuthenticationException`, `ConnectionException`, `TimeoutException`,
`DuplicateKeyException`, `BulkWriteException`, `ValidationException`, and more — all extending the
package's `MongoException`.

### Under Swoole: blocking

`MongoConnection` is one per worker (`#[Singleton]`), never pooled. ext-mongodb's libmongoc opens its own sockets,
which Swoole's coroutine hooks do not reach, so every MongoDB call stops the whole worker until it answers (proven
by `tests/Integration/SwooleBlockingTest.php`); a pool of clients would buy no concurrency, and libmongoc already
pools connections inside the client. Use MongoDB in commands, queue workers and scheduled jobs, not on hot HTTP
paths.

## Architecture

`MongoConnection` owns a `MongoDB\Client` and drives its lifecycle (backoff connect, ping, exception
translation). `Database` and `Collection` expose the fluent API; the query builders compile to the
options the underlying library accepts.

```mermaid
graph TD
    APP["Application"]
    CONN["MongoConnection<br/><br/>lifecycle, backoff reconnect,<br/>exception translation, query log"]
    DB["Database → Collection<br/><br/>Find / Update / Delete builders,<br/>Document over BSON"]
    CONFIG["MongoConfig<br/><br/>hosts, topology, timeouts<br/>(#[Config('mongodb')])"]
    LIB["mongodb/mongodb + ext-mongodb<br/><br/>MongoDB\\Client, MongoDB\\Driver\\*"]

    APP --> CONN
    CONFIG --> CONN
    CONN --> DB
    DB --> LIB
    CONN --> LIB
```

## Testing

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # All three
```

The unit suite runs with no server. The integration suite connects to a MongoDB at `127.0.0.1:27017`
and **skips automatically when none is reachable**.

## License

MIT.

**This repository is a read-only mirror**, generated by CI from
[phpdot/monorepo](https://github.com/phpdot/monorepo). [Pull requests](https://github.com/phpdot/monorepo/pulls)
and [issues](https://github.com/phpdot/monorepo/issues) belong in the monorepo.
