<?php

declare(strict_types=1);

/**
 * One provider, as data: its addresses, what it is asked for, and how its answers are read. A provider's quirks are values here, never code.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Provider;

use PHPdot\Contracts\Security\Secret;
use PHPdot\OAuth2\Client\Exception\InvalidConfigurationException;
use SensitiveParameter;

final readonly class ProviderDefinition
{
    /**
     * @param string $code The name the application knows the provider by
     * @param string $authorize Where the person is sent
     * @param string $token Where a code or a refresh token is exchanged
     * @param string $keys Where the provider publishes the keys that sign its ID tokens
     * @param string $issuer Who signs the ID tokens. A provider with one issuer per tenant names the claim in braces: "https://login.example/{tid}/v2.0"
     * @param list<string> $scopes
     * @param string $clientId
     * @param Secret $clientSecret Unused when an assertion is given
     * @param bool $pkce Whether the provider takes a code challenge
     * @param bool $nonce Whether the provider takes a nonce and returns it in the ID token
     * @param array<string, string> $extras Sent with every request to authorize
     * @param array<string, string> $choose Sent when the person should pick which of their accounts to use
     * @param list<string> $subject The claims that together name the account for good, joined by ":"
     * @param array<string, list<bool|int|string>> $vouches Claim → the values that mean the provider vouches for the email. Empty: its word about an email never counts
     * @param list<string> $algorithms The algorithms its ID tokens may be signed with
     * @param string|null $revoke Where a token is revoked, when the provider has such an address
     * @param ClientAssertion|null $assertion Set when the client secret is a token the client signs
     *
     * @throws InvalidConfigurationException When a value cannot be used
     */
    public function __construct(
        public string $code,
        public string $authorize,
        public string $token,
        public string $keys,
        public string $issuer,
        public array $scopes,
        public string $clientId,
        #[SensitiveParameter]
        public Secret $clientSecret,
        public bool $pkce = true,
        public bool $nonce = true,
        public array $extras = [],
        public array $choose = [],
        public array $subject = ['sub'],
        public array $vouches = [],
        public array $algorithms = ['RS256'],
        public string|null $revoke = null,
        #[SensitiveParameter]
        public ClientAssertion|null $assertion = null,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $code) !== 1) {
            throw InvalidConfigurationException::for('provider code', 'it is lower-case letters, digits, "-" and "_", at most 64');
        }

        foreach (['authorize' => $authorize, 'token' => $token, 'keys' => $keys, 'revoke' => $revoke ?? $token] as $name => $url) {
            if (preg_match('#^https://[^\s/?\#]+(/[^\s\#]*)?$#D', $url) !== 1) {
                throw InvalidConfigurationException::for("provider {$code}, {$name}", 'it is an absolute https address');
            }
        }

        if ($clientId === '' || $issuer === '' || $subject === [] || $algorithms === []) {
            throw InvalidConfigurationException::for("provider {$code}", 'it needs a client id, an issuer, the claims that name an account and at least one algorithm');
        }
    }
}
