<?php

declare(strict_types=1);

/**
 * Random tokens: made from the system's secure source, stored only as a hash, and compared in
 * constant time.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto;

use InvalidArgumentException;
use SensitiveParameter;

final class Token
{
    public const int LEAST_BYTES = 16;

    /**
     * A new random token, safe in a URL: 32 bytes give 43 characters.
     *
     * @throws InvalidArgumentException When fewer than 16 bytes are asked for
     */
    public static function generate(int $bytes = 32): string
    {
        if ($bytes < self::LEAST_BYTES) {
            throw new InvalidArgumentException('A token is at least ' . self::LEAST_BYTES . ' random bytes.');
        }

        return sodium_bin2base64(random_bytes($bytes), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /**
     * What is stored in place of the token: its SHA-256, 64 hexadecimal characters. Only for
     * tokens made by generate(), which are too random to guess; never for a password.
     */
    public static function hash(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Whether the given token is the one whose hash was stored, compared in constant time.
     */
    public static function matches(#[SensitiveParameter] string $token, string $storedHash): bool
    {
        return hash_equals($storedHash, self::hash($token));
    }

    /**
     * Whether two secret texts are the same, compared in constant time.
     */
    public static function equals(#[SensitiveParameter] string $known, #[SensitiveParameter] string $given): bool
    {
        return hash_equals($known, $given);
    }
}
