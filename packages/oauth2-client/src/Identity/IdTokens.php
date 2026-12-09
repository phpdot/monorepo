<?php

declare(strict_types=1);

/**
 * Verifies a provider's ID token: signed by the provider's own key, issued by it, for this client, in date, and answering this request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Identity;

use PHPdot\Container\Attribute\Singleton;
use PHPdot\Jwt\Exception\JwtException;
use PHPdot\Jwt\Expectation;
use PHPdot\Jwt\TokenVerifier;
use PHPdot\OAuth2\Client\Contract\KeySourcesInterface;
use PHPdot\OAuth2\Client\Provider\ProviderDefinition;

#[Singleton]
final readonly class IdTokens
{
    private const int LEEWAY = 60;

    public function __construct(
        private KeySourcesInterface $keys,
    ) {}

    /**
     * The token's claims, or null when it does not stand. The issuer is accepted with or
     * without its "https://", as some providers write it both ways.
     *
     * @return array<string, mixed>|null
     */
    public function claims(ProviderDefinition $provider, string $token, string $nonce, int $now): array|null
    {
        $issuers = array_values(array_unique([$provider->issuer, (string) preg_replace('#^https://#', '', $provider->issuer)]));

        try {
            return new TokenVerifier($this->keys->of($provider), $provider->algorithms)->verify(
                $token,
                new Expectation($issuers, $provider->clientId, $provider->nonce ? $nonce : null, self::LEEWAY),
                $now,
            );
        } catch (JwtException) {
            return null;
        }
    }
}
