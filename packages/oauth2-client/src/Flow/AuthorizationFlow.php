<?php

declare(strict_types=1);

/**
 * The authorization-code flow: sends the person to the provider with a state, a nonce and a code challenge kept in their session, and believes exactly one answer per request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Flow;

use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Contract\TransportInterface;
use PHPdot\OAuth2\Client\Exception\InvalidConfigurationException;
use PHPdot\OAuth2\Client\Identity\IdTokens;
use PHPdot\OAuth2\Client\Identity\ProviderAccounts;
use PHPdot\OAuth2\Client\Provider\ProviderDefinition;
use SensitiveParameter;

#[Singleton]
final readonly class AuthorizationFlow
{
    public const string SIGN_IN = 'signin';

    public const string CONNECT_IDENTITY = 'connect-identity';

    public const string CONNECT_SERVICE = 'connect-service';

    public const string PROVE = 'prove';

    public const string CONFIRM = 'confirm';

    private const string PENDING = 'oauth2.pending';

    private const int LIFETIME = 600;

    private const int KEPT = 5;

    private const int PROOF_SECONDS = 300;

    public function __construct(
        private TransportInterface $transport,
        private IdTokens $tokens,
        private ProviderAccounts $accounts,
        private OAuth2ClientConfig $config,
    ) {}

    /**
     * The address to send the person to.
     *
     * @param ProviderDefinition $provider
     * @param SessionInterface $session
     * @param string $purpose One of the constants; it comes back with the arrival
     * @param int $now
     * @param array<string, scalar> $carried Brought back with the arrival
     * @param bool $dated For a proof: whether the provider says when the person signed in, so a fresh sign-in can be demanded
     *
     * @throws InvalidConfigurationException When no redirect address is configured
     */
    public function begin(ProviderDefinition $provider, SessionInterface $session, string $purpose, int $now, array $carried = [], bool $dated = false): string
    {
        $state = self::random();
        $nonce = self::random();
        $verifier = self::random() . self::random();
        $redirect = $this->config->redirectFor($provider->code);

        $pending = array_slice([...$this->pending($session, $now), $state => [
            'provider' => $provider->code,
            'purpose' => $purpose,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'carried' => $carried,
            'at' => $now,
            'dated' => $dated,
        ]], -self::KEPT, null, true);

        $session->set(self::PENDING, $pending);

        return $provider->authorize . (str_contains($provider->authorize, '?') ? '&' : '?') . http_build_query([
            'response_type' => 'code',
            'client_id' => $provider->clientId,
            'redirect_uri' => $redirect,
            'scope' => implode(' ', $provider->scopes),
            'state' => $state,
            ...($provider->nonce ? ['nonce' => $nonce] : []),
            ...($provider->pkce ? [
                'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
                'code_challenge_method' => 'S256',
            ] : []),
            ...(in_array($purpose, [self::CONNECT_IDENTITY, self::PROVE], true) ? $provider->choose : []),
            ...($purpose === self::PROVE && $dated ? ['prompt' => 'login', 'max_age' => '0'] : []),
            ...$provider->extras,
        ]);
    }

    /**
     * Why the request with this state was made, while it is still waiting for its answer.
     */
    public function asked(SessionInterface $session, string $state, int $now): string|null
    {
        return $this->pending($session, $now)[$state]['purpose'] ?? null;
    }

    /**
     * Believes the provider's answer once: the request is spent whatever comes of it.
     *
     * @return Arrival|null Null when the answer is not believed
     */
    public function finish(ProviderDefinition $provider, SessionInterface $session, string $state, #[SensitiveParameter] string $code, int $now): Arrival|null
    {
        $pending = $this->pending($session, $now);
        $request = $pending[$state] ?? null;
        unset($pending[$state]);
        $session->set(self::PENDING, $pending);

        if ($request === null || $request['provider'] !== $provider->code || $code === '') {
            return null;
        }

        $answer = $this->transport->post($provider->token, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->config->redirectFor($provider->code),
            'client_id' => $provider->clientId,
            'client_secret' => ClientCredentials::secret($provider, $now),
            ...($provider->pkce ? ['code_verifier' => $request['verifier']] : []),
        ]);

        if ($answer === null || $answer->status !== 200) {
            return null;
        }

        $token = $answer->text('id_token');
        $claims = $token === '' ? null : $this->tokens->claims($provider, $token, $request['nonce'], $now);
        $shown = $claims['auth_time'] ?? null;

        if ($request['purpose'] === self::PROVE && $now - $request['at'] > self::PROOF_SECONDS) {
            return null;
        }

        if ($request['purpose'] === self::PROVE && $request['dated'] && (!is_int($shown) || abs($now - $shown) > self::PROOF_SECONDS)) {
            return null;
        }

        $account = $claims === null ? null : $this->accounts->read($provider, $claims);

        return $account === null ? null : new Arrival($request['purpose'], $account, $request['carried'], TokenSet::from($answer, $now));
    }

    /**
     * @return array<string, array{provider: string, purpose: string, nonce: string, verifier: string, carried: array<string, scalar>, at: int, dated: bool}>
     */
    private function pending(SessionInterface $session, int $now): array
    {
        $stored = $session->get(self::PENDING);
        $pending = [];

        foreach (is_array($stored) ? $stored : [] as $state => $request) {
            if (!is_string($state) || !is_array($request)) {
                continue;
            }

            $provider = $request['provider'] ?? null;
            $purpose = $request['purpose'] ?? null;
            $nonce = $request['nonce'] ?? null;
            $verifier = $request['verifier'] ?? null;
            $at = $request['at'] ?? null;
            $carried = [];

            foreach (is_array($request['carried'] ?? null) ? $request['carried'] : [] as $name => $value) {
                if (is_string($name) && is_scalar($value)) {
                    $carried[$name] = $value;
                }
            }

            if (is_string($provider) && is_string($purpose) && is_string($nonce) && is_string($verifier) && is_int($at) && $now - $at <= self::LIFETIME) {
                $pending[$state] = ['provider' => $provider, 'purpose' => $purpose, 'nonce' => $nonce, 'verifier' => $verifier, 'carried' => $carried, 'at' => $at, 'dated' => ($request['dated'] ?? null) === true];
            }
        }

        return $pending;
    }

    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
