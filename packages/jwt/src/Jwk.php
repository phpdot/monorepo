<?php

declare(strict_types=1);

/**
 * Writes a public key as a JWK, for the key set an issuer publishes.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt;

use PHPdot\Jwt\Exception\InvalidKeyException;

final class Jwk
{
    private const array CURVES = ['prime256v1' => ['P-256', 32], 'secp384r1' => ['P-384', 48]];

    /**
     * @param string $publicKey A PEM public key for the RSA and EC algorithms; the base64 of the 32-byte public key for EdDSA
     * @param string $algorithm
     * @param string $keyId
     *
     * @throws InvalidKeyException When the key is not a public key for that algorithm
     *
     * @return array<string, string>
     */
    public static function fromPublicKey(string $publicKey, string $algorithm, string $keyId): array
    {
        $type = Algorithm::keyType($algorithm);

        if ($keyId === '') {
            throw InvalidKeyException::emptyKeyId();
        }

        $jwk = ['kty' => $type, 'use' => 'sig', 'alg' => $algorithm, 'kid' => $keyId];

        if ($type === 'OKP') {
            $raw = base64_decode($publicKey, true);

            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw InvalidKeyException::unreadable($algorithm);
            }

            return [...$jwk, 'crv' => 'Ed25519', 'x' => self::encode($raw)];
        }

        $key = str_contains($publicKey, 'PRIVATE KEY') ? false : openssl_pkey_get_public($publicKey);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        while (openssl_error_string() !== false) {
            continue;
        }

        if ($details === false) {
            throw InvalidKeyException::unreadable($algorithm);
        }

        $rsa = is_array($details['rsa'] ?? null) ? $details['rsa'] : [];
        $ec = is_array($details['ec'] ?? null) ? $details['ec'] : [];
        [$n, $e, $x, $y, $name] = [$rsa['n'] ?? null, $rsa['e'] ?? null, $ec['x'] ?? null, $ec['y'] ?? null, $ec['curve_name'] ?? null];

        if ($type === 'RSA' && $details['type'] === OPENSSL_KEYTYPE_RSA && is_string($n) && is_string($e)) {
            return [...$jwk, 'n' => self::encode($n), 'e' => self::encode($e)];
        }

        $curve = is_string($name) ? (self::CURVES[$name] ?? null) : null;

        if ($type === 'EC' && $curve !== null && is_string($x) && is_string($y) && $curve[0] === ($algorithm === 'ES256' ? 'P-256' : 'P-384')) {
            return [
                ...$jwk,
                'crv' => $curve[0],
                'x' => self::encode(str_pad($x, $curve[1], "\0", STR_PAD_LEFT)),
                'y' => self::encode(str_pad($y, $curve[1], "\0", STR_PAD_LEFT)),
            ];
        }

        throw InvalidKeyException::unreadable($algorithm);
    }

    /**
     * The document an issuer serves at its key-set address.
     *
     * @param list<array<string, string>> $jwks
     *
     * @return array{keys: list<array<string, string>>}
     */
    public static function set(array $jwks): array
    {
        return ['keys' => $jwks];
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
