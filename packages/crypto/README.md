# phpdot/crypto

Encryption, signing, tokens and keys. Every value is sealed or signed **for a purpose**: what
was made for one use is never accepted for another, as if every use had its own key while the
configuration holds one.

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
| `ext-sodium` | `*` |
| `phpdot/console` | `^0.7` |
| `phpdot/contracts` | `^0.7` |
| `symfony/console` | `^8.0` |

## Installation

```bash
composer require phpdot/crypto
```

## Usage

```php
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;

$crypto = new Crypto(new CryptoConfig(key: $key));

$sealed = $crypto->encrypt($value, 'provider.client_secret');   // "v1.1.…"
$crypto->decrypt($sealed, 'provider.client_secret');            // the value, or DecryptionFailedException
$crypto->open($sealed, 'provider.client_secret');               // the value, or null
$crypto->stale($sealed);                                        // sealed with an older key? seal it again

$mac = $crypto->mac($value, 'device');                          // 32 raw bytes
$crypto->verifies($mac, $value, 'device');                      // constant-time
```

`Crypto` is the `CipherInterface` and the `SignerInterface` of `phpdot/contracts`, so a package
that keeps a secret at rest or signs what it stores asks for one of those and never for this
package.

### Purpose

One key signs a device cookie (`device=123`) and a password-reset link (`user=123`). Without a
purpose the signature of `123` is the same in both, and whoever holds the cookie can build the
link. With one — `mac('123', 'device')`, `mac('123', 'reset')` — neither works as the other.
The same holds for a sealed value copied into another column, or into another owner's row when
the owner is part of the purpose:

```php
$crypto->encrypt($secret, 'two_step.secret:' . $userId);
```

A purpose is never empty.

### A signature that expires

```php
$mac = $crypto->macFor('user=123', 'link.reset', seconds: 3600);   // "1765200000.…", safe in a URL
$crypto->verifiesStill($mac, 'user=123', 'link.reset');            // false once the hour has passed
```

The expiry is signed with the data, so it cannot be pushed back.

### Keys and rotation

```bash
php bin/console crypto:key
```

prints a key: 32 random bytes as 43 characters. Keep it outside the code and the database.

```php
// config/crypto.php
return [
    'key'   => $env('CRYPTO_KEY'),
    'keyId' => 2,
    'older' => $env('CRYPTO_OLDER_KEYS'),   // "1:the-first-key", or [1 => 'the-first-key']
];
```

| Key | Default | Meaning |
|---|---|---|
| `key` | — | The current key, at least 32 bytes. It seals and signs |
| `keyId` | `1` | Its id, written inside every sealed value. Raise it with every new key |
| `older` | `[]` | Older keys by id. They open and verify what they made, and never seal or sign |

To rotate: put the new key in `key`, raise `keyId`, move the old key to `older` under its id.
Everything sealed before still opens; `stale()` says which values to seal again; once none is
left, drop the old key. A sealed value names its key, so nothing is opened by trial.

### Tokens

```php
use PHPdot\Crypto\Token;

$token = Token::generate();              // 43 URL-safe characters
$stored = Token::hash($token);           // what the database keeps
Token::matches($given, $stored);         // constant-time
Token::equals($known, $given);           // constant-time, for two secret texts
```

`Token::hash()` is for tokens made by `generate()`, which are too random to guess. A password
is never hashed with it.

## Architecture

| Part | How |
|---|---|
| Sealing | XChaCha20-Poly1305 with a random nonce; the version, the key id and the purpose are authenticated with the value |
| Signing | HMAC-SHA256 over the kind of signature, the purpose with its length, and the data. A timed signature is another kind and carries its expiry apart from the data, so neither is ever accepted as the other |
| Sub-keys | Each key gives one sub-key to seal with and one to sign with (HKDF-SHA256) |
| Sealed text | `v1.{key id}.{base64url(nonce + sealed)}` |

## Testing

```bash
composer check
```

## License

MIT
