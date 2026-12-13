# phpdot/password

Everything about a password: hashing it, deciding whether it is good enough to accept, and
finding out whether it is known from a breach — without the password ever leaving the server.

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
| `ext-intl` | `*` |
| `ext-mbstring` | `*` |
| `phpdot/contracts` | `^0.7` |
| `psr/container` | `^2.0` |
| `psr/http-client` | `^1.0` |
| `psr/http-factory` | `^1.0` |
| `psr/http-message` | `^2.0` |

## Installation

```bash
composer require phpdot/password
```

## Usage

### Hashing

```php
use PHPdot\Password\Config\PasswordConfig;
use PHPdot\Password\PasswordHasher;

$hasher = new PasswordHasher(new PasswordConfig(pepper: $pepper, pepperId: 2, olderPeppers: [1 => $oldPepper]));

$hash = $hasher->hash($plain);      // "p2:$argon2id$…"
$hasher->verify($plain, $hash);     // bool
$hasher->needsRehash($hash);        // an older pepper or an older cost: hash again at the next sign-in
```

- **Argon2id, named explicitly** — never `PASSWORD_DEFAULT`, so the algorithm does not change
  with a PHP version. The cost comes from configuration.
- **The pepper** is a secret kept outside the database. The password is keyed with it before
  Argon2id, so a stolen users table alone cannot be guessed against. It is optional: without
  one the hash is plain Argon2id.
- **The pepper's id is inside the hash** (`p2:`). After a rotation the older pepper still
  verifies and `needsRehash()` is true, so each hash is upgraded quietly at its next sign-in.
- **A hash that names no pepper still verifies**, read one way: as made without a pepper, or —
  with `bareHashesKeyed` — as made with pepper 1 before ids were written. It asks to be made
  again once a pepper is set.
- Every verification runs Argon2id exactly once, also for a hash whose pepper is gone, so no
  account is told apart by time.

`PasswordHasher` is the `PasswordHasherInterface` of `phpdot/contracts`.

### The policy

```php
use PHPdot\Password\PasswordPolicy;
use PHPdot\Password\PasswordProblem;

$problem = $policy->check($password, about: [$email, $name, $username]);   // null = accepted
```

The rules run cheapest first and stop at the first problem:

| Problem | Rule |
|---|---|
| `TooShort` | Fewer than `minLength` **characters**, so a script of several bytes a letter counts correctly |
| `TooLong` | More than `maxBytes` **bytes**, which keeps a huge input away from Argon2id |
| `Weak` | Only a pattern: one piece of up to three characters repeated, or nothing but runs of four or more — one character, letters or digits in order, keys along a keyboard row |
| `Common` | In the list of the hundred thousand most used passwords, in any case |
| `Personal` | Built on a site word, or on a piece of four characters or more of the person's email, name or username. Text is folded first, so `ｎｅｔ５` and `N.e.t.5` are caught; bytes that are not UTF-8 are refused |
| `Breached` | Known from a breach. Asked last, and only about a password that passed every other rule |

Leave out of `about` what the person never chose, such as a generated username: it means
nothing in a password.

The answer is an enum; an application maps each case to its own error. With
[`phpdot/validator`](https://github.com/phpdot/validator):

```php
use PHPdot\Password\Validation\PasswordRules;

$rules = PasswordRules::for($policy, [
    PasswordProblem::TOO_SHORT->value => AuthErrors::PASSWORD_TOO_SHORT,
    PasswordProblem::COMMON->value   => AuthErrors::PASSWORD_COMMON,
    // a problem without an error is not checked as a rule
], about: [$email, $name]);
```

`translations/en/password.php` holds English text for each `PasswordProblem`, keyed by its value
(`password.errors.too_short`, … `password.errors.breached`). With `phpdot/package` the translator reads
it by itself, and an application replaces any of them by defining the same key.

### Breached passwords

`Contract\BreachLookupInterface` answers `true`, `false`, or `null` when it could not answer. A lookup
that cannot answer **lets the password through** and a notice is logged
(`password.breach_lookup_unanswered`, channel `security`), so sign-up never stops because a
service is down.

`Breach\RangeBreachLookup` looks up by k-anonymity: only the first five characters of the
password's SHA-1 are given to a `Contract\RangeSourceInterface`, and the match is made locally against
the rows that come back. A row with a count of zero is padding and matches nothing.

In a phpdot application the package's provider (`PasswordDefinitions`) chooses the source by `breachUrl`. Empty
(the default), it is `Breach\NoRangeSource`: every range is empty, nothing leaves the server, and no password is
found breached. Set, it is `Breach\HttpRangeSource` on that URL, asking through a phpdot/http-client of its own
whose every call ends within two seconds (without phpdot/http-client the boot stops):

```php
// config/password.php
return [
    'breachUrl' => 'https://ranges.example.com/range/',    // https only; the prefix is appended
    'breachUserAgent' => 'my-app',                          // how the application names itself; optional
];
```

`HttpRangeSource` asks through any PSR-18 client and asks for padded answers.

**The PSR-18 client you bind MUST have a timeout** (2 seconds suggested, for connecting and for
the whole request). PSR-18 has no per-request timeout, so this package cannot set one: a client
without it lets one slow answer hold a sign-up for as long as the service likes.

A status other than 200, a failing client or an oversized answer all mean "could not ask", which
never stops a sign-up.

`Breach\FakeBreachLookup` is for tests.

### Configuration

```php
// config/password.php
return [
    'pepper'       => $env('PASSWORD_PEPPER'),
    'pepperId'     => 2,
    'olderPeppers' => $env('PASSWORD_OLDER_PEPPERS'),   // "1:the-first-pepper", or [1 => '…']
    'siteWords'    => ['acme'],
];
```

| Key | Default | Meaning |
|---|---|---|
| `pepper` | `''` | The current pepper; none when empty |
| `pepperId` | `1` | Its id, written in every hash. Raise it with every new pepper |
| `olderPeppers` | `[]` | Older peppers by id: they verify, and never hash |
| `memoryCost` | `65536` | Argon2id memory, in KiB |
| `timeCost` | `4` | Argon2id passes |
| `threads` | `1` | Argon2id threads |
| `minLength` | `10` | The fewest characters |
| `maxBytes` | `1024` | The most bytes |
| `siteWords` | `[]` | Words of the site itself that no password may be built on |
| `bareHashesKeyed` | `false` | What a stored hash without a pepper id is: `false`, made without a pepper; `true`, made with pepper 1 |

## Architecture

The list of common passwords ships whole in `resources/common-passwords.txt` (97,745 entries,
lower-cased), because the shortest accepted length is configurable: with a minimum of eight,
`password1` must still be refused. It is read once per process for each length, keeping only
the entries a password of that length could be.

The list is the NCSC's "top 100,000 passwords". It contains public sector information licensed
under the Open Government Licence v3.0.

## Testing

```bash
composer check
```

## License

MIT
