<?php

declare(strict_types=1);

/**
 * Reads an account out of an ID token's claims, by the rules the provider's definition gives.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Identity;

use PHPdot\Container\Attribute\Singleton;
use PHPdot\OAuth2\Client\Provider\ProviderDefinition;

#[Singleton]
final readonly class ProviderAccounts
{
    /**
     * @param array<string, mixed> $claims
     *
     * @return ProviderAccount|null Null when the claims do not name an account
     */
    public function read(ProviderDefinition $provider, array $claims): ProviderAccount|null
    {
        $parts = [];

        foreach ($provider->subject as $claim) {
            $part = self::text($claims, $claim);

            if ($part === '') {
                return null;
            }

            $parts[] = $part;
        }

        $email = mb_strtolower(trim(self::text($claims, 'email')));
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 254 ? null : $email;
        $avatar = self::text($claims, 'picture');

        return new ProviderAccount(
            provider: $provider->code,
            subject: implode(':', $parts),
            email: $email,
            vouched: $email !== null && self::vouches($provider, $claims),
            name: self::name($claims, $email),
            avatar: $avatar === '' ? null : $avatar,
        );
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function vouches(ProviderDefinition $provider, array $claims): bool
    {
        foreach ($provider->vouches as $claim => $values) {
            if (array_key_exists($claim, $claims) && in_array($claims[$claim], $values, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function name(array $claims, string|null $email): string
    {
        $name = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', self::text($claims, 'name')));
        $name = $name !== '' ? $name : trim((string) preg_replace('/[\s\p{C}]+/u', ' ', self::text($claims, 'given_name') . ' ' . self::text($claims, 'family_name')));
        $name = $name !== '' || $email === null ? $name : substr($email, 0, (int) strrpos($email, '@'));

        return mb_substr($name, 0, 200);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function text(array $claims, string $name): string
    {
        $value = $claims[$name] ?? null;

        return is_string($value) ? $value : '';
    }
}
