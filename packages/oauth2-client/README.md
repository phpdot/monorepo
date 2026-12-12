# phpdot/oauth2-client

An OAuth 2.0 and OpenID Connect client with two uses: **identity** — who is this person,
once, by the provider's ID token — and **access** — acting as the person for months, with
tokens that are kept sealed and renewed by one daemon. A provider is a definition made of
data; there is no code per provider.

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
| `phpdot/jwt` | `^0.7` |
| `psr/container` | `^2.0` |
| `psr/event-dispatcher` | `^1.0` |
| `psr/http-client` | `^1.0` |
| `psr/http-factory` | `^1.0` |
| `psr/http-message` | `^2.0` |
| `psr/simple-cache` | `^3.0` |
| `symfony/console` | `^8.0` |

The application binds a PSR-18 client with its PSR-17 factories, a `CipherInterface` (such as
`phpdot/crypto`) for the access half, and `phpdot/database` for the ready connection store.

**The PSR-18 client you bind MUST have a timeout** (2 seconds suggested, for connecting and for
the whole request). PSR-18 has no per-request timeout, so this package cannot set one: without it
a provider that answers slowly holds a sign-in request, and a refresh pass, for as long as it likes.

## Installation

```bash
composer require phpdot/oauth2-client
```

## Usage

### Configuration

```php
return [
    'redirect' => 'https://app.example/oauth/{provider}/callback',
    'providers' => [
        'acme' => [
            'authorize' => 'https://id.acme.example/authorize',
            'token' => 'https://id.acme.example/token',
            'keys' => 'https://id.acme.example/keys',
            'issuer' => 'https://id.acme.example',
            'scopes' => ['openid', 'email', 'profile'],
            'client_id' => '…',
            'client_secret' => '…',
            'vouches' => ['email_verified' => [true, 'true']],
        ],
    ],
];
```

The redirect address is absolute and comes from configuration; it is never built from the
request. Every provider address is https.

A provider's quirks are values of its definition:

| Key | Default | Meaning |
|---|---|---|
| `pkce`, `nonce` | `true` | Whether the provider takes a code challenge and a nonce |
| `extras` | `[]` | Sent with every request to authorize |
| `choose` | `[]` | Sent when the person should pick one of their accounts |
| `subject` | `['sub']` | The claims that name the account for good, joined by `:` |
| `vouches` | `[]` | Claim → the values that mean the provider vouches for the email |
| `issuer` | | May name a claim in braces for one issuer per tenant: `https://login.example/{tid}/v2.0` |
| `algorithms` | `['RS256']` | What its ID tokens may be signed with |
| `revoke` | none | Where a token is revoked |
| `assertion` | none | For a client secret that is a token the client signs: `key`, `key_id`, `algorithm`, `issuer`, `audience`, `seconds` |
| `enabled` | `true` | `false` switches the provider off |

Definitions kept elsewhere — a database an administrator edits — come through an
implementation of `Contract\ProviderRepositoryInterface`.

### Identity

```php
$url = $flow->begin($provider, $session, AuthorizationFlow::SIGN_IN, time(), carried: ['remember' => true]);

// on the callback
$arrival = $flow->finish($provider, $session, $state, $code, time());

if ($arrival !== null) {
    $arrival->account->subject;   // the provider's permanent name for the account
    $arrival->account->email;     // lower-cased, or null when it is not an address
    $arrival->account->vouched;   // whether the provider vouches the email is theirs
}
```

- The state, the nonce and the PKCE verifier are kept in the person's session; the last five
  requests, each for ten minutes.
- An answer is believed once: the request is spent whatever comes of it, and a state nobody
  sent does not spend a real one.
- The ID token is verified by `phpdot/jwt`: the provider's own key, issuer, audience, dates,
  nonce.
- `AuthorizationFlow::PROVE` asks for proof of presence: the answer must come back within five
  minutes, and with `dated: true` the provider must say the person signed in just now.

### Access

```php
$id = $connections->connect($owner, 'acme', $arrival->account->subject, $arrival->tokens, time());

$token = $connections->accessToken($id, time())->reveal();   // only read, never refreshed here

$connections->disconnect($id, time());
```

```bash
php bin/console oauth:migration  # writes the migration for the connections table into database/migrations, once
php bin/console database:migrate
php bin/console oauth:refresh --watch    # under a supervisor; several may run (without --watch: one pass)
```

- The package never touches the database: it creates no table and runs no migration. `oauth:migration` writes the
  migration for the table the `table` setting names (`oauth_connections`; `auth.oauth_connections` puts it in a schema)
  into the project's `database/migrations/<year>/<month>/`, once: run again, it finds it by its name
  (`oauth_keeps_its_connections`) and writes nothing. The file is the project's from then on (schema, roles, grants,
  row level security); keep `table` naming the same table.
- Tokens are stored sealed with `CipherInterface`, for a purpose that holds the connection's
  id: a sealed token copied into another row does not open there.
- **Only the daemon refreshes.** It renews every token with less than `refreshAhead` seconds
  left (600), holding the connection with a lease that one refresher at a time can win, so a
  provider that replaces the refresh token on every use never sees an old one. A renewed
  token is left alone for half its life, so one that lives less than the window is not
  renewed on every pass.
- `accessToken()` throws `TokenExpired` when the token ran out and has not been renewed yet,
  and `ConnectionUnavailable` when the connection is broken, revoked or unknown.
- A provider answering `invalid_grant` marks the connection `broken` and dispatches
  `Event\ConnectionBroke`; the owner connects again. A passing failure is retried after
  `retrySeconds` (300). Only the provider's error code is recorded, never its text.

## Architecture

| Class | Does |
|---|---|
| `Flow\AuthorizationFlow` | The authorization-code flow with state, nonce and PKCE |
| `Flow\Arrival`, `Flow\TokenSet` | Who came back, and the tokens handed over |
| `Identity\IdTokens`, `Identity\ProviderAccounts` | ID token verification; claims → account |
| `Identity\RemoteKeySources` | Each provider's published keys |
| `Access\Connections` | Connect, read the token, disconnect |
| `Access\Refresher` | One pass of the refresh daemon |
| `Contract\ConnectionStoreInterface` | `Store\DatabaseConnectionStore`, `Store\InMemoryConnectionStore` |
| `Contract\ProviderRepositoryInterface` | `Provider\ConfigProviderRepository` |
| `Contract\TransportInterface` | `Transport\Psr18Transport` |
| `Cli\MigrationCommand`, `Cli\RefreshCommand` | `oauth:migration`, `oauth:refresh` |

## Testing

```bash
composer check
```

The store contract runs against SQLite, MySQL and PostgreSQL.

## License

MIT
