<?php

declare(strict_types=1);

/**
 * What the client proves itself to a provider with: its fixed secret, or a short-lived token it signs.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Flow;

use PHPdot\Jwt\TokenSigner;
use PHPdot\OAuth2\Client\Provider\ProviderDefinition;

final class ClientCredentials
{
    public static function secret(ProviderDefinition $provider, int $now): string
    {
        $assertion = $provider->assertion;

        if ($assertion === null) {
            return $provider->clientSecret->reveal();
        }

        return new TokenSigner($assertion->key->reveal(), $assertion->algorithm, $assertion->keyId)->sign([
            'iss' => $assertion->issuer,
            'iat' => $now,
            'exp' => $now + $assertion->seconds,
            'aud' => $assertion->audience,
            'sub' => $provider->clientId,
        ]);
    }
}
