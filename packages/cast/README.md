# phpdot/cast

Narrowing casts for values that arrive as `mixed` — a request body, a query string, a database row — with
the default as the caller's argument. One class, `To`, static methods; its only dependency is the PSR-7
interfaces (`psr/http-message`), for reading a request. It replaces inline
`is_string()` / `is_numeric()` checks and keeps static analysis strict without a cast it cannot trust.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `psr/http-message` | `^2.0` |

## Installation

```bash
composer require phpdot/cast
```

## Usage

```php
use PHPdot\Cast\To;

$body = $request->getParsedBody();

$email = To::string($body['email'] ?? null);          // '' when absent; trimmed
$note  = To::nullIfBlank($body['note'] ?? null);      // null when blank
$page  = To::int($query['page'] ?? null, 1);          // 1 when absent or not an integer
$limit = To::int($query['limit'] ?? null, null);      // null keeps "absent" apart from 0
$open  = To::bool($query['open'] ?? null);            // on / yes / 1 / true
$id    = To::uuid($args['id'] ?? null);               // null unless a lowercase UUID
```

| Method | Answers |
|---|---|
| `string($value, $default = '', $trim = true)` | A string, an integer, a float, a boolean (`'true'` / `'false'`) or a `Stringable` as text; the default for anything else |
| `nullIfBlank($value, $trim = true)` | The same text, or `null` when it is empty — `'0'` is not empty |
| `int($value, $default = 0)` | An integer; the default when absent or when the cast would lose something (`'7.5'`). A `null` default returns `int\|null` |
| `float($value, $default = 0.0)` | A float, or the default |
| `bool($value, $default = false)` | `true` for `1, true, yes, y, on`; `false` for `0, false, no, n, off`; the default otherwise. A `null` default returns `bool\|null` |
| `array($value)` | The array, or `[]` |
| `uuid($value)` | A lowercase UUID, or `null` |
| `uuids($value)` | The UUIDs named by `a`, `a,b` or `[a, b]`, lowercased, each once |
| `id($value)` | An integer as it is, anything else as text |
| `integers($value)` | The positive integers named by `3`, `3,7` or `[3, 7]`, each once |
| `instant($value)` | An instant (a `DateTimeInterface`, or ISO-8601 / database text with any offset; no offset is UTC) written ISO-8601 in UTC with microseconds, always 27 characters (`2026-12-15T09:00:00.000000Z`); `null` when it is not one, a date that does not exist included |

### A request as one array

A door hands its service one array, never the request, so an API or an MCP call can hand it an array of the
same shape:

```php
$input = To::flatten($request);
```

| Method | Answers |
|---|---|
| `flatten(ServerRequestInterface $request)` | The body (below), with a list's envelope folded in: `filter`'s keys at the top; `_meta`'s keys at the top, `_meta.cursor` also as `after` (unless `after` is given), `_meta.sort` (`{field, dir}`) as `sort` and `dir` (`'asc'`, or `'desc'` when `dir` is below zero; dropped when the field is blank); then the query string. On a clash the earlier wins: filter, then meta, then body, then query |
| `json(ServerRequestInterface $request)` | The body as an array: the stream's JSON when it decodes to an array (some servers, Swoole among them, leave a JSON post's parsed body null), the parsed body otherwise, `[]` when neither is an array |

An array or an object that is not `Stringable` is never read as a string: `To::string(['x'])` is the
default, so `email[]=x` cannot pass as an email address.

## Testing

```bash
composer check
```

## License

MIT
