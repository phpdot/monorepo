<?php

declare(strict_types=1);

/**
 * Signs tokens with one private key. The key's id goes in every token's header, so whoever
 * verifies finds the right public key.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt;

use Firebase\JWT\JWT;
use PHPdot\Jwt\Exception\InvalidKeyException;
use SensitiveParameter;
use Throwable;

final readonly class TokenSigner
{
    /**
     * @param string $privateKey A PEM private key for RS256 and ES256; the base64 of the 64-byte secret key for EdDSA
     * @param string $algorithm RS256, ES256 or EdDSA
     * @param string $keyId
     *
     * @throws InvalidKeyException When the algorithm is not one of them, the id is empty, or the key is not a key for that algorithm
     */
    public function __construct(
        #[SensitiveParameter]
        private string $privateKey,
        private string $algorithm,
        private string $keyId,
    ) {
        if (!in_array($algorithm, Algorithm::SIGNS, true)) {
            throw InvalidKeyException::unsupportedAlgorithm($algorithm);
        }

        if ($keyId === '') {
            throw InvalidKeyException::emptyKeyId();
        }

        if (!self::fits($privateKey, $algorithm)) {
            throw InvalidKeyException::unreadable($algorithm);
        }
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @throws InvalidKeyException When the key could not sign
     */
    public function sign(array $claims): string
    {
        try {
            return JWT::encode($claims, $this->privateKey, $this->algorithm, $this->keyId);
        } catch (Throwable) {
            throw InvalidKeyException::unreadable($this->algorithm);
        }
    }

    private static function fits(#[SensitiveParameter] string $privateKey, string $algorithm): bool
    {
        if ($algorithm === 'EdDSA') {
            $raw = base64_decode($privateKey, true);

            return $raw !== false && strlen($raw) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES;
        }

        $key = openssl_pkey_get_private($privateKey);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        while (openssl_error_string() !== false) {
            continue;
        }

        if ($details === false) {
            return false;
        }

        $ec = is_array($details['ec'] ?? null) ? $details['ec'] : [];

        return $algorithm === 'RS256'
            ? $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048
            : $details['type'] === OPENSSL_KEYTYPE_EC && ($ec['curve_name'] ?? null) === 'prime256v1';
    }
}
