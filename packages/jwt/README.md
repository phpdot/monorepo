# phpdot/jwt

Signed tokens on top of `firebase/php-jwt`: key sets that follow an issuer's rotation, claims
checks, an algorithm allow-list tied to each key, signing, and publishing a key set. Encoding,
signing and signature verification stay in the library; nothing cryptographic is written here.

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
| `ext-openssl` | `*` |
| `ext-sodium` | `*` |
| `firebase/php-jwt` | `^7.2` |
| `psr/http-client` | `^1.0` |
| `psr/http-factory` | `^1.0` |
| `psr/http-message` | `^2.0` |
| `psr/simple-cache` | `^3.0` |

## Installation

```bash
composer require phpdot/jwt
```

## Usage

### Verifying an issuer's token

```php
use PHPdot\Jwt\Expectation;
use PHPdot\Jwt\KeySet\RemoteKeySet;
use PHPdot\Jwt\TokenVerifier;

$keys = new RemoteKeySet($http, $requests, 'https://issuer.example/keys', $cache);
$verifier = new TokenVerifier($keys, ['RS256']);

$claims = $verifier->verify($token, new Expectation(
    issuers: ['https://issuer.example'],
    audience: $clientId,
    nonce: $nonce,
));
```

`verify()` returns the claims or throws `InvalidTokenException`; its `reason` is for the log and
never repeats the token.

- **The token cannot choose how it is verified.** Its `alg` must be on the allow-list, the key
  it names must be of that algorithm's kind (`RSA`, `EC`, `OKP`), and a key that states an
  `alg` or a `use` must state this one and `sig`. Shared-secret algorithms and `none` cannot be
  put on the list at all.
- **Claims:** `iss` is one of the expected issuers, exactly — an issuer with one address per
  tenant is written `https://login.example/{tid}/v2.0` and filled from the token's own claim; `aud` is the audience, or lists it
  with `azp` naming it; `exp` is required; `exp` and `nbf` are forgiven `leeway` seconds (60);
  `nonce` matches when one is expected.
- **Rotation:** a token that names a key nobody has seen makes the key set ask the issuer
  again. Between two attempts, successful or not, `floorSeconds` (60) always pass, so neither
  made-up key ids nor an issuer that is down become a stream of requests. An issuer that
  cannot be reached leaves the keys already held in use.

`RemoteKeySet` fetches over https only, keeps the keys `keepSeconds` (3600), and shares them
between processes through any PSR-16 cache. `StaticKeySet` holds a fixed set.

### Signing

```php
use PHPdot\Jwt\TokenSigner;

$signer = new TokenSigner($privateKeyPem, 'ES256', 'key-1');
$token = $signer->sign(['iss' => 'me', 'aud' => 'them', 'exp' => time() + 300]);
```

`RS256` (2048 bits or more), `ES256` (P-256) and `EdDSA` (the base64 of the 64-byte secret
key). The key is checked when the signer is built, and no message ever carries key material.

### Publishing a key set

```php
use PHPdot\Jwt\Jwk;

$document = Jwk::set([Jwk::fromPublicKey($publicKeyPem, 'ES256', 'key-1')]);
```

## Architecture

| Class | Does |
|---|---|
| `TokenVerifier` | Picks the key, checks algorithm against key, verifies, checks claims |
| `Expectation` | The issuers, audience, nonce and leeway a token must meet |
| `Contract\KeySourceInterface` | Where public keys come from: `keys(fresh)` |
| `KeySet\RemoteKeySet` | An issuer's keys over PSR-18, kept in PSR-16, refetched under a floor |
| `KeySet\StaticKeySet` | A fixed key set |
| `TokenSigner` | Signs claims with one private key and its id |
| `Jwk` | Writes a public key as a JWK, and the key-set document |
| `Algorithm` | The algorithms verified and signed, and each one's key type |

**The PSR-18 client given to `RemoteKeySet` MUST have a timeout** (2 seconds suggested, for
connecting and for the whole request). PSR-18 has no per-request timeout, so this package cannot
set one: without it an issuer that answers slowly holds every verification that needs fresh keys.

## Testing

```bash
composer check
```

## License

MIT
