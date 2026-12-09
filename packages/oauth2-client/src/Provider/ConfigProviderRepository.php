<?php

declare(strict_types=1);

/**
 * Reads provider definitions from configuration.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Provider;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Security\Secret;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Contract\ProviderRepositoryInterface;
use PHPdot\OAuth2\Client\Exception\InvalidConfigurationException;
use SensitiveParameter;

#[Singleton]
#[Binds(ProviderRepositoryInterface::class)]
final readonly class ConfigProviderRepository implements ProviderRepositoryInterface
{
    public function __construct(
        private OAuth2ClientConfig $config,
    ) {}

    public function find(string $code): ProviderDefinition|null
    {
        $known = $this->config->providers[$code] ?? null;

        return is_array($known) && ($known['enabled'] ?? true) !== false ? self::read($code, $known) : null;
    }

    /**
     * A definition from its array form: the keys are the constructor's names in snake case
     * ("client_id", "client_secret"), and "assertion" is an array of its own.
     *
     * @param array<array-key, mixed> $known
     *
     * @throws InvalidConfigurationException When a value cannot be used
     */
    public static function read(string $code, #[SensitiveParameter] array $known): ProviderDefinition
    {
        $assertion = $known['assertion'] ?? null;
        $revoke = self::text($known, 'revoke');
        $vouches = [];

        foreach (is_array($known['vouches'] ?? null) ? $known['vouches'] : [] as $claim => $values) {
            $vouches[(string) $claim] = array_values(array_filter(is_array($values) ? $values : [$values], static fn(mixed $value): bool => is_bool($value) || is_int($value) || is_string($value)));
        }

        return new ProviderDefinition(
            code: $code,
            authorize: self::text($known, 'authorize'),
            token: self::text($known, 'token'),
            keys: self::text($known, 'keys'),
            issuer: self::text($known, 'issuer'),
            scopes: self::texts($known['scopes'] ?? null),
            clientId: self::text($known, 'client_id'),
            clientSecret: new Secret(self::text($known, 'client_secret')),
            pkce: ($known['pkce'] ?? true) !== false,
            nonce: ($known['nonce'] ?? true) !== false,
            extras: self::pairs($known['extras'] ?? null),
            choose: self::pairs($known['choose'] ?? null),
            subject: array_key_exists('subject', $known) ? self::texts($known['subject']) : ['sub'],
            vouches: $vouches,
            algorithms: array_key_exists('algorithms', $known) ? self::texts($known['algorithms']) : ['RS256'],
            revoke: $revoke === '' ? null : $revoke,
            assertion: is_array($assertion) ? new ClientAssertion(
                key: new Secret(self::text($assertion, 'key')),
                keyId: self::text($assertion, 'key_id'),
                algorithm: self::text($assertion, 'algorithm'),
                issuer: self::text($assertion, 'issuer'),
                audience: self::text($assertion, 'audience'),
                seconds: is_int($assertion['seconds'] ?? null) ? $assertion['seconds'] : 300,
            ) : null,
        );
    }

    /**
     * @param array<array-key, mixed> $from
     */
    private static function text(#[SensitiveParameter] array $from, string $name): string
    {
        $value = $from[$name] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @return list<string>
     */
    private static function texts(mixed $given): array
    {
        $given = is_string($given) ? preg_split('/[\s,]+/', $given, -1, PREG_SPLIT_NO_EMPTY) : $given;
        $texts = [];

        foreach (is_array($given) ? $given : [] as $one) {
            if (is_string($one) && $one !== '') {
                $texts[] = $one;
            }
        }

        return $texts;
    }

    /**
     * @return array<string, string>
     */
    private static function pairs(mixed $given): array
    {
        $pairs = [];

        foreach (is_array($given) ? $given : [] as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $pairs[$name] = (string) $value;
            }
        }

        return $pairs;
    }
}
