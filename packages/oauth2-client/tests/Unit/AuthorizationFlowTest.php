<?php

declare(strict_types=1);

/**
 * The authorization-code flow: what is sent, what is kept, and which answers are believed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Unit;

use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Exception\InvalidConfigurationException;
use PHPdot\OAuth2\Client\Flow\Arrival;
use PHPdot\OAuth2\Client\Flow\AuthorizationFlow;
use PHPdot\OAuth2\Client\Identity\IdTokens;
use PHPdot\OAuth2\Client\Identity\ProviderAccounts;
use PHPdot\OAuth2\Client\Tests\Support\FakeProvider;
use PHPdot\Session\Session;
use PHPdot\Session\SessionId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AuthorizationFlowTest extends TestCase
{
    private const string BACK = 'https://app.test/oauth/acme/callback';

    private const int NOW = 1_800_000_000;

    private FakeProvider $provider;

    private AuthorizationFlow $flow;

    private Session $session;

    protected function setUp(): void
    {
        $this->provider = new FakeProvider();
        $this->flow = new AuthorizationFlow($this->provider, new IdTokens($this->provider), new ProviderAccounts(), new OAuth2ClientConfig(redirect: 'https://app.test/oauth/{provider}/callback'));
        $this->session = new Session(SessionId::generate(), time(), time());
    }

    #[Test]
    public function thePersonIsSentWithAStateANonceAndAChallengeAndComesBackAsWhoTheProviderSays(): void
    {
        $sent = $this->begin(carried: ['remember' => true]);

        self::assertSame('https://provider.test/authorize', strtok($this->flow->begin($this->provider->definition(), new Session(SessionId::generate(), time(), time()), AuthorizationFlow::SIGN_IN, self::NOW), '?'));
        self::assertSame('code', $sent['response_type']);
        self::assertSame('the-client', $sent['client_id']);
        self::assertSame(self::BACK, $sent['redirect_uri']);
        self::assertSame('openid email profile', $sent['scope']);
        self::assertSame('S256', $sent['code_challenge_method']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $sent['state']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $sent['code_challenge']);

        $arrival = $this->finish($sent, $this->provider->approve($this->claims($sent)));

        self::assertInstanceOf(Arrival::class, $arrival);
        self::assertSame(AuthorizationFlow::SIGN_IN, $arrival->purpose);
        self::assertSame(['remember' => true], $arrival->carried);
        self::assertSame('acme', $arrival->account->provider);
        self::assertSame('account-42', $arrival->account->subject);
        self::assertSame('ada@mail.test', $arrival->account->email);

        $posted = $this->provider->posted[0];
        self::assertSame('authorization_code', $posted['grant_type']);
        self::assertSame('the-client-secret', $posted['client_secret']);
        self::assertSame(self::BACK, $posted['redirect_uri']);
        self::assertSame($sent['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $posted['code_verifier'], true)), '+/', '-_'), '='));
    }

    #[Test]
    public function theAddressThePersonComesBackToIsTheConfiguredOneAndNothingElse(): void
    {
        $unset = new AuthorizationFlow($this->provider, new IdTokens($this->provider), new ProviderAccounts(), new OAuth2ClientConfig());

        try {
            $unset->begin($this->provider->definition(), $this->session, AuthorizationFlow::SIGN_IN, self::NOW);
            self::fail('a flow without a configured redirect address began');
        } catch (InvalidConfigurationException $refused) {
            self::assertStringContainsString('redirect', $refused->getMessage());
        }

        foreach (['/oauth/callback', '//app.test/callback', 'http://app.test/callback', 'https://app.test/callback?next=1', 'https://{provider}.test/callback', 'javascript:alert(1)'] as $address) {
            try {
                new OAuth2ClientConfig(redirect: $address);
                self::fail($address . ' was accepted');
            } catch (InvalidConfigurationException $refused) {
                self::assertStringContainsString('redirect', $refused->getMessage());
            }
        }

        self::assertSame('http://localhost:8080/oauth/acme/back', new OAuth2ClientConfig(redirect: 'http://localhost:8080/oauth/{provider}/back')->redirectFor('acme'));
    }

    #[Test]
    public function anAnswerIsBelievedOnce(): void
    {
        $sent = $this->begin();

        self::assertInstanceOf(Arrival::class, $this->finish($sent, $this->provider->approve($this->claims($sent))));
        self::assertNull($this->finish($sent, $this->provider->approve($this->claims($sent))));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unbelieved(): array
    {
        return [
            'a state this browser never sent' => ['state'],
            'an answer that comes too late' => ['late'],
            'an answer meant for another provider' => ['provider'],
            'no code at all' => ['code'],
            'a token signed by somebody else' => ['signer'],
            'a token made for another application' => ['audience'],
            'a token from another issuer' => ['issuer'],
            'a token from another issuer, written bare' => ['bare'],
            'a token not valid yet' => ['early'],
            'a token for several parties that does not name us as the one it was issued to' => ['parties'],
            'a token that has run out' => ['expired'],
            'a token answering another request' => ['nonce'],
            'a token that names nobody' => ['subject'],
            'a provider that does not answer' => ['away'],
            'a provider that answers with an error' => ['error'],
            'an answer without an ID token' => ['tokenless'],
        ];
    }

    #[Test]
    public function anIssuerWrittenWithoutItsSchemeIsTheSameIssuer(): void
    {
        $sent = $this->begin();

        self::assertInstanceOf(Arrival::class, $this->finish($sent, $this->provider->approve(['iss' => 'provider.test'] + $this->claims($sent))));
    }

    #[Test]
    #[DataProvider('unbelieved')]
    public function everyOtherAnswerIsRefused(string $case): void
    {
        $sent = $this->begin();
        $claims = $this->claims($sent);
        $definition = $this->provider->definition($case === 'provider' ? 'another' : 'acme');
        $now = $case === 'late' ? self::NOW + 601 : self::NOW;

        $claims = match ($case) {
            'audience' => ['aud' => 'another-client'] + $claims,
            'issuer' => ['iss' => 'https://elsewhere.test'] + $claims,
            'bare' => ['iss' => 'elsewhere.test'] + $claims,
            'early' => ['nbf' => self::NOW + 600] + $claims,
            'parties' => ['aud' => ['the-client', 'another-client'], 'azp' => 'another-client'] + $claims,
            'expired' => ['exp' => self::NOW - 120] + $claims,
            'nonce' => ['nonce' => 'another-request'] + $claims,
            'subject' => ['sub' => ''] + $claims,
            'tokenless' => [],
            default => $claims,
        };

        $code = match ($case) {
            'code' => '',
            'error' => 'a-code-the-provider-refuses',
            default => $this->provider->approve($claims, $case === 'signer' ? new FakeProvider() : null),
        };

        if ($case === 'away') {
            $this->provider->goAway();
        }

        $state = $case === 'state' ? 'a-state-nobody-sent' : $sent['state'];

        self::assertNull($this->flow->finish($definition, $this->session, $state, $code, $now));

        $after = $this->flow->finish($this->provider->definition(), $this->session, $sent['state'], new FakeProvider()->approve([]), self::NOW);

        self::assertNull($after);
    }

    #[Test]
    public function aStateNobodySentDoesNotSpendTheRealRequest(): void
    {
        $sent = $this->begin();

        self::assertNull($this->flow->finish($this->provider->definition(), $this->session, 'a-state-nobody-sent', 'any-code', self::NOW));
        self::assertInstanceOf(Arrival::class, $this->finish($sent, $this->provider->approve($this->claims($sent))));
    }

    #[Test]
    public function aTenantsIssuerIsReadFromTheTokenItself(): void
    {
        $definition = $this->provider->definition('tenanted', 'https://login.test/{tid}/v2.0', subject: ['tid', 'oid']);
        parse_str((string) parse_url($this->flow->begin($definition, $this->session, AuthorizationFlow::SIGN_IN, self::NOW), PHP_URL_QUERY), $sent);

        $claims = ['iss' => 'https://login.test/tenant-9/v2.0', 'tid' => 'tenant-9', 'oid' => 'object-3', 'sub' => 'pairwise'] + $this->claims($sent);
        $arrival = $this->flow->finish($definition, $this->session, self::text($sent, 'state'), $this->provider->approve($claims), self::NOW);

        self::assertInstanceOf(Arrival::class, $arrival);
        self::assertSame('tenant-9:object-3', $arrival->account->subject);

        parse_str((string) parse_url($this->flow->begin($definition, $this->session, AuthorizationFlow::SIGN_IN, self::NOW), PHP_URL_QUERY), $again);
        $another = ['iss' => 'https://login.test/tenant-1/v2.0', 'tid' => 'tenant-9', 'oid' => 'object-3'] + $this->claims($again);

        self::assertNull($this->flow->finish($definition, $this->session, self::text($again, 'state'), $this->provider->approve($another), self::NOW), 'the issuer is another tenant\'s');
    }

    #[Test]
    public function aProviderThatTakesNeitherChallengeNorNonceIsSentNeither(): void
    {
        $definition = $this->provider->definition('plain', pkce: false, nonce: false);
        parse_str((string) parse_url($this->flow->begin($definition, $this->session, AuthorizationFlow::SIGN_IN, self::NOW), PHP_URL_QUERY), $sent);

        self::assertArrayNotHasKey('code_challenge', $sent);
        self::assertArrayNotHasKey('nonce', $sent);

        $claims = $this->claims($sent);
        unset($claims['nonce']);

        self::assertInstanceOf(
            Arrival::class,
            $this->flow->finish($definition, $this->session, self::text($sent, 'state'), $this->provider->approve($claims), self::NOW),
        );
        self::assertArrayNotHasKey('code_verifier', $this->provider->posted[0]);
    }

    #[Test]
    public function aProofFromAProviderThatDoesNotDateItsSignInsMustComeBackWithinFiveMinutes(): void
    {
        $definition = $this->provider->definition();
        parse_str((string) parse_url($this->flow->begin($definition, $this->session, AuthorizationFlow::PROVE, self::NOW), PHP_URL_QUERY), $late);
        parse_str((string) parse_url($this->flow->begin($definition, $this->session, AuthorizationFlow::PROVE, self::NOW), PHP_URL_QUERY), $sent);

        self::assertArrayNotHasKey('prompt', $sent);
        self::assertArrayNotHasKey('max_age', $sent);
        self::assertSame(AuthorizationFlow::PROVE, $this->flow->asked($this->session, self::text($sent, 'state'), self::NOW));
        self::assertNull($this->flow->asked($this->session, 'not-a-state', self::NOW));

        self::assertNull($this->flow->finish($definition, $this->session, self::text($late, 'state'), $this->provider->approve($this->claims($late)), self::NOW + 301));

        $arrival = $this->flow->finish($definition, $this->session, self::text($sent, 'state'), $this->provider->approve($this->claims($sent)), self::NOW + 299);

        self::assertInstanceOf(Arrival::class, $arrival);
        self::assertSame(AuthorizationFlow::PROVE, $arrival->purpose);
        self::assertNull($this->flow->asked($this->session, self::text($sent, 'state'), self::NOW + 299));
    }

    #[Test]
    public function aProofFromAProviderThatDatesItsSignInsNeedsItToSayTheySignedInJustNow(): void
    {
        $definition = $this->provider->definition();
        $ask = function () use ($definition): array {
            parse_str((string) parse_url($this->flow->begin($definition, $this->session, AuthorizationFlow::PROVE, self::NOW, [], true), PHP_URL_QUERY), $sent);

            return $sent;
        };

        $sent = $ask();
        self::assertSame(['login', '0'], [self::text($sent, 'prompt'), self::text($sent, 'max_age')]);
        self::assertArrayNotHasKey('prompt', $this->begin());

        foreach ([null, self::NOW - 3600, 'just now'] as $shown) {
            $sent = $ask();
            $claims = ($shown === null ? [] : ['auth_time' => $shown]) + $this->claims($sent);

            self::assertNull($this->flow->finish($definition, $this->session, self::text($sent, 'state'), $this->provider->approve($claims), self::NOW));
        }

        $sent = $ask();
        $arrival = $this->flow->finish($definition, $this->session, self::text($sent, 'state'), $this->provider->approve(['auth_time' => self::NOW - 20] + $this->claims($sent)), self::NOW);

        self::assertInstanceOf(Arrival::class, $arrival);
        self::assertSame(AuthorizationFlow::PROVE, $arrival->purpose);
    }

    #[Test]
    public function connectingOrProvingAsksTheProviderToLetThePersonPickWhichAccount(): void
    {
        $choosing = $this->provider->definition(choose: ['prompt' => 'select_account']);
        $sent = function (string $purpose, bool $dated = false) use ($choosing): array {
            parse_str((string) parse_url($this->flow->begin($choosing, $this->session, $purpose, self::NOW, [], $dated), PHP_URL_QUERY), $query);

            return $query;
        };

        self::assertSame('select_account', $sent(AuthorizationFlow::CONNECT_IDENTITY)['prompt'] ?? null);
        self::assertSame('select_account', $sent(AuthorizationFlow::PROVE)['prompt'] ?? null);
        self::assertArrayNotHasKey('prompt', $sent(AuthorizationFlow::SIGN_IN));
        self::assertSame(['login', '0'], [$sent(AuthorizationFlow::PROVE, true)['prompt'] ?? null, $sent(AuthorizationFlow::PROVE, true)['max_age'] ?? null], 'a dated proof still demands a fresh sign-in');
    }

    #[Test]
    public function onlyTheLastFewRequestsAreKept(): void
    {
        $first = $this->begin();

        for ($i = 0; $i < 5; $i++) {
            $this->begin();
        }

        self::assertNull($this->finish($first, $this->provider->approve($this->claims($first))));
    }

    #[Test]
    public function theTokensTheProviderHandsOverComeBackWithTheArrivalAndNeverShowInADump(): void
    {
        $sent = $this->begin();
        $code = $this->provider->approve($this->claims($sent), tokens: ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600, 'scope' => 'files.read files.write']);
        $arrival = $this->finish($sent, $code);

        self::assertNotNull($arrival?->tokens);
        self::assertSame('access-1', $arrival->tokens->access->reveal());
        self::assertSame('refresh-1', $arrival->tokens->refresh?->reveal());
        self::assertSame(self::NOW + 3600, $arrival->tokens->expiresAt);
        self::assertSame(['files.read', 'files.write'], $arrival->tokens->scopes);
        self::assertStringNotContainsString('access-1', print_r($arrival, true) . json_encode($arrival->tokens));
        self::assertStringNotContainsString('refresh-1', print_r($arrival, true));
    }

    /**
     * @param array<string, scalar> $carried
     *
     * @return array<string, string>
     */
    private function begin(array $carried = []): array
    {
        $url = $this->flow->begin($this->provider->definition(), $this->session, AuthorizationFlow::SIGN_IN, self::NOW, $carried);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $sent);
        $query = [];

        foreach ($sent as $name => $value) {
            $query[(string) $name] = is_string($value) ? $value : '';
        }

        return $query;
    }

    /**
     * @param array<string, string> $sent
     */
    private function finish(array $sent, string $code): Arrival|null
    {
        return $this->flow->finish($this->provider->definition(), $this->session, $sent['state'], $code, self::NOW);
    }

    /**
     * @param array<array-key, mixed> $sent
     *
     * @return array<string, mixed>
     */
    private function claims(array $sent): array
    {
        return [
            'iss' => 'https://provider.test',
            'aud' => 'the-client',
            'exp' => self::NOW + 3600,
            'nonce' => self::text($sent, 'nonce'),
            'sub' => 'account-42',
            'email' => 'Ada@Mail.test',
            'email_verified' => true,
            'given_name' => 'Ada',
            'family_name' => 'Lovelace',
        ];
    }

    /**
     * @param array<array-key, mixed> $from
     */
    private static function text(array $from, string $name): string
    {
        $value = $from[$name] ?? null;

        return is_string($value) ? $value : '';
    }
}
