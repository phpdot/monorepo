<?php

declare(strict_types=1);

/**
 * The tokens a provider handed over for acting as the person.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Flow;

use PHPdot\Contracts\Security\Secret;
use PHPdot\OAuth2\Client\Transport\Answer;
use SensitiveParameter;

final readonly class TokenSet
{
    /**
     * @param Secret $access
     * @param Secret|null $refresh
     * @param int|null $expiresAt When the access token runs out; null when the provider gave no lifetime
     * @param list<string> $scopes What the provider says was granted; empty when it did not say
     */
    public function __construct(
        #[SensitiveParameter]
        public Secret $access,
        #[SensitiveParameter]
        public Secret|null $refresh,
        public int|null $expiresAt,
        public array $scopes,
    ) {}

    /**
     * @return self|null Null when the answer carries no access token
     */
    public static function from(#[SensitiveParameter] Answer $answer, int $now): self|null
    {
        $access = $answer->text('access_token');
        $refresh = $answer->text('refresh_token');
        $lifetime = $answer->fields['expires_in'] ?? null;
        $lifetime = is_string($lifetime) && ctype_digit($lifetime) ? (int) $lifetime : $lifetime;

        if ($access === '') {
            return null;
        }

        $scopes = preg_split('/[\s,]+/', $answer->text('scope'), -1, PREG_SPLIT_NO_EMPTY);

        return new self(
            new Secret($access),
            $refresh === '' ? null : new Secret($refresh),
            is_int($lifetime) && $lifetime > 0 ? $now + $lifetime : null,
            $scopes === false ? [] : $scopes,
        );
    }
}
