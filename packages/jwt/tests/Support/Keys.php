<?php

declare(strict_types=1);

/**
 * Key pairs made once for the tests.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\Tests\Support;

use RuntimeException;

final class Keys
{
    /**
     * @var array<string, array{private: string, public: string}>
     */
    private static array $made = [];

    /**
     * @return array{private: string, public: string}
     */
    public static function rsa(string $name = 'rsa', int $bits = 2048): array
    {
        return self::$made[$name] ??= self::openssl(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
    }

    /**
     * @return array{private: string, public: string}
     */
    public static function ec(string $name = 'ec', string $curve = 'prime256v1'): array
    {
        return self::$made[$name] ??= self::openssl(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
    }

    /**
     * @return array{private: string, public: string}
     */
    public static function ed(string $name = 'ed'): array
    {
        if (!isset(self::$made[$name])) {
            $pair = sodium_crypto_sign_keypair();
            self::$made[$name] = [
                'private' => base64_encode(sodium_crypto_sign_secretkey($pair)),
                'public' => base64_encode(sodium_crypto_sign_publickey($pair)),
            ];
        }

        return self::$made[$name];
    }

    /**
     * @param array<string, int|string> $options
     *
     * @return array{private: string, public: string}
     */
    private static function openssl(array $options): array
    {
        $key = openssl_pkey_new($options);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $private = '';

        if ($key === false || $details === false || !openssl_pkey_export($key, $private) || !is_string($private) || !is_string($details['key'] ?? null)) {
            throw new RuntimeException('A test key could not be made.');
        }

        return ['private' => $private, 'public' => $details['key']];
    }
}
