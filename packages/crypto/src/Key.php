<?php

declare(strict_types=1);

/**
 * Makes a key for the configuration.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto;

final class Key
{
    /**
     * A new key: 32 random bytes as 43 URL-safe characters, to be kept outside the code and the
     * database.
     */
    public static function generate(): string
    {
        return sodium_bin2base64(random_bytes(Keyring::KEY_BYTES), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }
}
