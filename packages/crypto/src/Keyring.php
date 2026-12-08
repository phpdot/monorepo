<?php

declare(strict_types=1);

/**
 * The keys in use: the current one seals and signs, the older ones only open and verify. Each
 * key gives two sub-keys, one to seal with and one to sign with, so neither is ever used for
 * the other.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto;

use PHPdot\Crypto\Exception\InvalidKeyException;
use SensitiveParameter;

final readonly class Keyring
{
    public const int KEY_BYTES = 32;

    private const int HIGHEST_ID = 999_999_999;

    private const string SEAL = 'phpdot/crypto v1 seal';

    private const string SIGN = 'phpdot/crypto v1 sign';

    /**
     * @var array<int, string>
     */
    private array $seal;

    /**
     * @var array<int, string>
     */
    private array $sign;

    /**
     * @param string $key The current key
     * @param int $currentId The current key's id
     * @param array<int, string> $older Older keys by id
     *
     * @throws InvalidKeyException When a key is missing or too short, or an id is out of range or repeated
     */
    public function __construct(
        #[SensitiveParameter]
        string $key,
        public int $currentId = 1,
        #[SensitiveParameter]
        array $older = [],
    ) {
        if ($key === '') {
            throw InvalidKeyException::missing();
        }

        if (isset($older[$currentId])) {
            throw InvalidKeyException::sameId($currentId);
        }

        $seal = [];
        $sign = [];

        foreach ([$currentId => $key] + $older as $id => $one) {
            if ($id < 1 || $id > self::HIGHEST_ID) {
                throw InvalidKeyException::invalidId($id);
            }

            if (strlen($one) < self::KEY_BYTES) {
                throw InvalidKeyException::tooShort($id === $currentId ? 'current' : "older ({$id})", self::KEY_BYTES);
            }

            $seal[$id] = hash_hkdf('sha256', $one, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, self::SEAL);
            $sign[$id] = hash_hkdf('sha256', $one, 32, self::SIGN);
        }

        $this->seal = $seal;
        $this->sign = $sign;
    }

    /**
     * Reads older keys written as text, the way an environment variable holds them:
     * "1:first-key,2:second-key". A key without its id is refused: a sealed value names the key
     * it was sealed with.
     *
     * @throws InvalidKeyException When an entry is not id:key
     *
     * @return array<int, string>
     */
    public static function parse(#[SensitiveParameter] string $older): array
    {
        $keys = [];

        foreach (explode(',', $older) as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            if (preg_match('/^([1-9][0-9]{0,8}):(.+)$/sD', $entry, $parts) !== 1 || isset($keys[(int) $parts[1]])) {
                throw InvalidKeyException::unreadableOlder();
            }

            $keys[(int) $parts[1]] = $parts[2];
        }

        ksort($keys);

        return $keys;
    }

    public function sealing(): string
    {
        return $this->seal[$this->currentId];
    }

    public function opening(int $id): string|null
    {
        return $this->seal[$id] ?? null;
    }

    public function signing(): string
    {
        return $this->sign[$this->currentId];
    }

    /**
     * @return list<string>
     */
    public function verifying(): array
    {
        return array_values($this->sign);
    }
}
