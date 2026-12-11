<?php

declare(strict_types=1);

/**
 * A stand-in provider: it signs ID tokens with its own key, answers the token endpoint from what it was told to, and remembers what it was sent.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Support;

use PHPdot\Contracts\Security\Secret;
use PHPdot\Jwt\Contract\KeySourceInterface;
use PHPdot\Jwt\Jwk;
use PHPdot\Jwt\KeySet\StaticKeySet;
use PHPdot\Jwt\TokenSigner;
use PHPdot\OAuth2\Client\Contract\KeySourcesInterface;
use PHPdot\OAuth2\Client\Contract\TransportInterface;
use PHPdot\OAuth2\Client\Provider\ClientAssertion;
use PHPdot\OAuth2\Client\Provider\ProviderDefinition;
use PHPdot\OAuth2\Client\Transport\Answer;
use RuntimeException;
use SensitiveParameter;

final class FakeProvider implements TransportInterface, KeySourcesInterface
{
    public const string KID = 'key-1';

    /**
     * @var list<array<string, string>>
     */
    public array $posted = [];

    /**
     * @var list<string>
     */
    public array $urls = [];

    /**
     * @var list<Answer|null>
     */
    public array $refreshes = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $codes = [];

    private readonly string $private;

    private readonly string $public;

    private bool $away = false;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $private = '';

        if ($key === false || $details === false || !openssl_pkey_export($key, $private) || !is_string($private) || !is_string($details['key'] ?? null)) {
            throw new RuntimeException('The stand-in provider could not make a key.');
        }

        $this->private = $private;
        $this->public = $details['key'];
    }

    /**
     * @param list<string> $subject
     * @param array<string, list<bool|int|string>> $vouches
     * @param array<string, string> $choose
     */
    public function definition(
        string $code = 'acme',
        string $issuer = 'https://provider.test',
        bool $pkce = true,
        bool $nonce = true,
        array $subject = ['sub'],
        array $vouches = ['email_verified' => [true, 'true']],
        array $choose = [],
        string|null $revoke = null,
        ClientAssertion|null $assertion = null,
    ): ProviderDefinition {
        return new ProviderDefinition(
            code: $code,
            authorize: 'https://provider.test/authorize',
            token: 'https://provider.test/token',
            keys: 'https://provider.test/keys',
            issuer: $issuer,
            scopes: ['openid', 'email', 'profile'],
            clientId: 'the-client',
            clientSecret: new Secret('the-client-secret'),
            pkce: $pkce,
            nonce: $nonce,
            choose: $choose,
            subject: $subject,
            vouches: $vouches,
            revoke: $revoke,
            assertion: $assertion,
        );
    }

    /**
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $tokens What the token endpoint returns beside the ID token
     */
    public function approve(array $claims, self|null $signer = null, array $tokens = ['access_token' => 'unused']): string
    {
        $code = bin2hex(random_bytes(8));
        $this->codes[$code] = $tokens + ($claims === [] ? [] : ['id_token' => ($signer ?? $this)->sign($claims)]);

        return $code;
    }

    /**
     * @return list<array<string, string>>
     */
    public function posted(): array
    {
        return $this->posted;
    }

    public function goAway(): void
    {
        $this->away = true;
    }

    public function post(string $url, #[SensitiveParameter] array $fields): Answer|null
    {
        $this->posted[] = $fields;
        $this->urls[] = $url;

        if ($this->away) {
            return null;
        }

        if (($fields['grant_type'] ?? '') === 'refresh_token') {
            return array_shift($this->refreshes);
        }

        $code = $fields['code'] ?? '';

        if (!isset($this->codes[$code])) {
            return str_ends_with($url, '/revoke') ? new Answer(200, []) : new Answer(400, ['error' => 'invalid_grant']);
        }

        $answer = $this->codes[$code];
        unset($this->codes[$code]);

        return new Answer(200, $answer);
    }

    public function of(ProviderDefinition $provider): KeySourceInterface
    {
        return new StaticKeySet($this->away ? [] : [Jwk::fromPublicKey($this->public, 'RS256', self::KID)]);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function sign(array $claims): string
    {
        return new TokenSigner($this->private, 'RS256', self::KID)->sign($claims);
    }
}
