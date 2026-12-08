<?php

declare(strict_types=1);

/**
 * The algorithms this package works with, and the kind of key each one needs. Only asymmetric
 * ones: a shared-secret algorithm is how a public key gets used as a secret.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt;

use PHPdot\Jwt\Exception\InvalidKeyException;

final class Algorithm
{
    /**
     * Algorithm → the JWK key type it needs.
     */
    public const array VERIFIES = [
        'RS256' => 'RSA',
        'RS384' => 'RSA',
        'RS512' => 'RSA',
        'PS256' => 'RSA',
        'ES256' => 'EC',
        'ES384' => 'EC',
        'EdDSA' => 'OKP',
    ];

    public const array SIGNS = ['RS256', 'ES256', 'EdDSA'];

    /**
     * @throws InvalidKeyException When the algorithm is not one of them
     */
    public static function keyType(string $algorithm): string
    {
        return self::VERIFIES[$algorithm] ?? throw InvalidKeyException::unsupportedAlgorithm($algorithm);
    }
}
