<?php

declare(strict_types=1);

/**
 * Connections: kept sealed, read without ever refreshing, renewed by the refresher alone, and ended.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Unit;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPdot\Contracts\Security\Secret;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Key as CryptoKey;
use PHPdot\OAuth2\Client\Access\Connection;
use PHPdot\OAuth2\Client\Access\Connections;
use PHPdot\OAuth2\Client\Access\ConnectionStatus;
use PHPdot\OAuth2\Client\Access\Refresher;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Event\ConnectionBroke;
use PHPdot\OAuth2\Client\Exception\ConnectionUnavailable;
use PHPdot\OAuth2\Client\Exception\TokenExpired;
use PHPdot\OAuth2\Client\Flow\TokenSet;
use PHPdot\OAuth2\Client\Provider\ClientAssertion;
use PHPdot\OAuth2\Client\Store\InMemoryConnectionStore;
use PHPdot\OAuth2\Client\Tests\Support\ArrayContainer;
use PHPdot\OAuth2\Client\Tests\Support\FakeProvider;
use PHPdot\OAuth2\Client\Tests\Support\FixedProviders;
use PHPdot\OAuth2\Client\Tests\Support\RecordingDispatcher;
use PHPdot\OAuth2\Client\Transport\Answer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

final class ConnectionsTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private FakeProvider $provider;

    private InMemoryConnectionStore $store;

    private Crypto $cipher;

    private Connections $connections;

    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        $this->provider = new FakeProvider();
        $this->store = new InMemoryConnectionStore();
        $this->cipher = new Crypto(new CryptoConfig(key: CryptoKey::generate()));
        $this->events = new RecordingDispatcher();
        $this->connections = new Connections($this->store, $this->cipher, new FixedProviders($this->provider->definition('storage', revoke: 'https://provider.test/revoke')), $this->provider);
    }

    #[Test]
    public function theTokensAreKeptSealedAndReadBack(): void
    {
        $id = $this->connect();
        $stored = $this->store->find($id);

        self::assertNotNull($stored);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        self::assertStringNotContainsString('access-1', $stored->accessToken);
        self::assertStringNotContainsString('refresh-1', (string) $stored->refreshToken);
        self::assertSame(['owner-1', 'storage', 'acct-1', ['files.read'], self::NOW + 3600], [$stored->owner, $stored->provider, $stored->accountId, $stored->scopes, $stored->expiresAt]);
        self::assertSame('access-1', $this->connections->accessToken($id, self::NOW)->reveal());
        self::assertSame([$id], array_column($this->connections->ownedBy('owner-1', 'storage'), 'id'));
    }

    #[Test]
    public function aSealedTokenCopiedIntoAnotherRowDoesNotOpenThere(): void
    {
        $first = $this->connect();
        $second = $this->connect(account: 'acct-2', access: 'access-2');
        $victim = $this->store->find($first);
        $other = $this->store->find($second);

        self::assertNotNull($victim);
        self::assertNotNull($other);

        $this->store->save(new Connection($second, $other->owner, $other->provider, $other->accountId, $other->scopes, $victim->accessToken, $victim->refreshToken, $other->expiresAt), self::NOW);

        try {
            $this->connections->accessToken($second, self::NOW);
            self::fail('a token sealed for one connection opened in another');
        } catch (ConnectionUnavailable $refused) {
            self::assertSame('unreadable', $refused->state);
        }
    }

    #[Test]
    public function aTokenThatRanOutIsNeverRefreshedByWhoeverReadsIt(): void
    {
        $id = $this->connect();

        self::assertSame('access-1', $this->connections->accessToken($id, self::NOW + 3599)->reveal());

        try {
            $this->connections->accessToken($id, self::NOW + 3600);
            self::fail('an expired token was handed out');
        } catch (TokenExpired $expired) {
            self::assertSame($id, $expired->connection);
            self::assertStringNotContainsString('access-1', $expired->getMessage());
        }

        self::assertSame([], $this->provider->posted, 'the reader asked the provider nothing');
        self::assertSame('endless', $this->connections->accessToken($this->connect(account: 'acct-3', access: 'endless', expiresIn: null), self::NOW + 999999)->reveal(), 'a token without a lifetime never runs out');
    }

    #[Test]
    public function aConnectionThatIsUnknownBrokenOrRevokedGivesNoToken(): void
    {
        $id = $this->connect(refresh: null);
        $this->refresher()->pass(self::NOW + 3500);
        $ended = $this->connect(account: 'acct-2');
        $this->connections->disconnect($ended, self::NOW);

        foreach ([[$id, 'broken'], [$ended, 'revoked'], ['no-such-connection', 'unknown']] as [$which, $state]) {
            try {
                $this->connections->accessToken($which, self::NOW);
                self::fail("a {$state} connection gave a token");
            } catch (ConnectionUnavailable $refused) {
                self::assertSame($state, $refused->state);
            }
        }
    }

    #[Test]
    public function connectingTheSameAccountAgainReplacesItsTokensUnderTheSameId(): void
    {
        $id = $this->connect();
        $this->connections->disconnect($id, self::NOW);

        self::assertSame($id, $this->connect(access: 'access-2', refresh: null, scopes: ''));
        self::assertSame('access-2', $this->connections->accessToken($id, self::NOW)->reveal());
        self::assertSame(ConnectionStatus::ACTIVE, $this->store->find($id)?->status);
        self::assertNotSame($id, $this->connect(owner: 'owner-2'), 'another owner connecting the same account is another connection');
        self::assertCount(1, $this->connections->ownedBy('owner-1'));
    }

    #[Test]
    public function aTokenAboutToRunOutIsRenewedAheadOfTimeAndARotatedRefreshTokenIsKept(): void
    {
        $id = $this->connect();
        $refresher = $this->refresher();

        self::assertSame(0, $refresher->pass(self::NOW + 2999), 'more than ten minutes left');
        self::assertSame([], $this->provider->posted);

        $this->provider->refreshes = [
            new Answer(200, ['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => '3600']),
            new Answer(200, ['access_token' => 'access-3', 'expires_in' => 3600]),
            new Answer(200, ['access_token' => 'access-4', 'expires_in' => 3600]),
        ];

        self::assertSame(1, $refresher->pass(self::NOW + 3001));
        self::assertSame(['refresh_token', 'refresh-1', 'the-client', 'the-client-secret'], [$this->provider->posted()[0]['grant_type'], $this->provider->posted()[0]['refresh_token'], $this->provider->posted()[0]['client_id'], $this->provider->posted()[0]['client_secret']]);
        self::assertSame('https://provider.test/token', $this->provider->urls[0]);
        self::assertSame('access-2', $this->connections->accessToken($id, self::NOW + 3700)->reveal(), 'whoever reads never waited');
        self::assertSame(0, $refresher->pass(self::NOW + 3002), 'renewed and let go: nothing is due');

        self::assertSame(1, $refresher->pass(self::NOW + 6500));
        self::assertSame('refresh-2', $this->provider->posted()[1]['refresh_token'], 'the rotated refresh token was the one kept');
        self::assertSame(1, $refresher->pass(self::NOW + 10000));
        self::assertSame('refresh-2', $this->provider->posted()[2]['refresh_token'], 'a provider that returns none leaves the kept one');
        self::assertSame('access-4', $this->connections->accessToken($id, self::NOW + 10001)->reveal());
        self::assertSame([], $this->events->events);
    }

    #[Test]
    public function aTokenThatLivesLessThanTheRefreshWindowIsRenewedOncePerHalfLifeNotOnEveryPass(): void
    {
        $id = $this->connect(expiresIn: 300);

        for ($i = 0; $i < 40; $i++) {
            $this->provider->refreshes[] = new Answer(200, ['access_token' => "short-{$i}", 'expires_in' => 300]);
        }

        $refresher = $this->refresher();

        self::assertSame(1, $refresher->pass(self::NOW + 1), 'due at once: it has less than the window left');
        self::assertCount(1, $this->provider->posted, 'and not again within the same pass');

        for ($second = 2; $second <= 150; $second += 5) {
            self::assertSame(0, $refresher->pass(self::NOW + $second));
        }

        self::assertCount(1, $this->provider->posted, 'left alone for half its life');
        self::assertSame(1, $refresher->pass(self::NOW + 152));
        self::assertSame('short-1', $this->connections->accessToken($id, self::NOW + 153)->reveal());
        self::assertCount(2, $this->provider->posted);
    }

    #[Test]
    public function aConnectionTheProviderNoLongerHonoursIsMarkedBrokenAndAnnouncedOnce(): void
    {
        $id = $this->connect();
        $this->provider->refreshes = [new Answer(400, ['error' => 'invalid_grant', 'error_description' => 'Token has been revoked for ada@mail.test'])];
        $refresher = $this->refresher();

        self::assertSame(0, $refresher->pass(self::NOW + 3500));
        self::assertSame(0, $refresher->pass(self::NOW + 9000));
        self::assertCount(1, $this->provider->posted, 'never asked again');
        self::assertSame([ConnectionStatus::BROKEN, 'invalid_grant'], [$this->store->find($id)?->status, $this->store->find($id)?->lastError]);
        self::assertCount(1, $this->events->events);

        $event = $this->events->events[0];

        self::assertInstanceOf(ConnectionBroke::class, $event);
        self::assertSame([$id, 'owner-1', 'storage', 'acct-1', 'invalid_grant'], [$event->connection, $event->owner, $event->provider, $event->accountId, $event->reason]);

        $silent = $this->connect(account: 'acct-2', refresh: null);
        new Refresher($this->store, $this->cipher, new FixedProviders($this->provider->definition('storage')), $this->provider, new OAuth2ClientConfig(), null)->pass(self::NOW + 3500);

        self::assertSame([ConnectionStatus::BROKEN, 'there is no refresh token'], [$this->store->find($silent)?->status, $this->store->find($silent)?->lastError], 'without a dispatcher it is still marked');
    }

    #[Test]
    public function aPassingFailureIsTriedAgainLaterAndNeverRecordsWhatTheProviderWrote(): void
    {
        $id = $this->connect();
        $this->provider->refreshes = [
            null,
            new Answer(503, ['error' => 'temporarily_unavailable']),
            new Answer(400, ['error' => 'Something with refresh-1 inside', 'error_description' => 'refresh-1']),
            new Answer(200, ['token_type' => 'bearer']),
            new Answer(200, ['access_token' => 'access-2', 'expires_in' => 3600]),
        ];
        $refresher = $this->refresher();
        $errors = [];

        foreach ([0, 301, 602, 903] as $after) {
            self::assertSame(0, $refresher->pass(self::NOW + 3500 + $after));
            self::assertSame(0, $refresher->pass(self::NOW + 3500 + $after + 200), 'left alone until the retry time');
            $errors[] = $this->store->find($id)?->lastError;
        }

        self::assertSame(['the provider did not answer', 'status 503 temporarily_unavailable', 'status 400', 'status 200'], $errors);
        self::assertSame(ConnectionStatus::ACTIVE, $this->store->find($id)?->status);
        self::assertSame([], $this->events->events);
        self::assertSame(1, $refresher->pass(self::NOW + 3500 + 1204));
        self::assertNull($this->store->find($id)?->lastError);
        self::assertCount(5, $this->provider->posted);
    }

    #[Test]
    public function aProviderThatIsNoLongerOfferedLeavesItsConnectionsAsTheyAre(): void
    {
        $id = $this->connect();
        $refresher = new Refresher($this->store, $this->cipher, new FixedProviders(), $this->provider, new OAuth2ClientConfig(), null);

        self::assertSame(0, $refresher->pass(self::NOW + 3500));
        self::assertSame([ConnectionStatus::ACTIVE, 'the provider is not offered'], [$this->store->find($id)?->status, $this->store->find($id)?->lastError]);
        self::assertSame([], $this->provider->posted);
    }

    #[Test]
    public function onePassRenewsNoMoreThanItsBatch(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->connect(account: "acct-{$i}");
            $this->provider->refreshes[] = new Answer(200, ['access_token' => "renewed-{$i}", 'expires_in' => 3600]);
        }

        $refresher = new Refresher($this->store, $this->cipher, new FixedProviders($this->provider->definition('storage')), $this->provider, new OAuth2ClientConfig(batch: 3), null);

        self::assertSame(3, $refresher->pass(self::NOW + 3500));
        self::assertSame(2, $refresher->pass(self::NOW + 3501));
        self::assertSame(0, $refresher->pass(self::NOW + 3502));
    }

    #[Test]
    public function disconnectingTellsTheProviderAndForgetsTheTokensEvenWhenItDoesNotAnswer(): void
    {
        $id = $this->connect();

        self::assertTrue($this->connections->disconnect($id, self::NOW));
        self::assertSame(['https://provider.test/revoke'], $this->provider->urls);
        self::assertSame(['token' => 'refresh-1', 'client_id' => 'the-client', 'client_secret' => 'the-client-secret'], $this->provider->posted[0]);
        self::assertSame([ConnectionStatus::REVOKED, '', null], [$this->store->find($id)?->status, $this->store->find($id)?->accessToken, $this->store->find($id)?->refreshToken]);
        self::assertFalse($this->connections->disconnect($id, self::NOW));
        self::assertFalse($this->connections->disconnect('no-such-connection', self::NOW));

        $away = $this->connect(account: 'acct-2', refresh: null);
        $this->provider->goAway();

        self::assertTrue($this->connections->disconnect($away, self::NOW));
        self::assertSame('access-1', $this->provider->posted[1]['token'], 'without a refresh token the access token is the one revoked');
        self::assertSame(ConnectionStatus::REVOKED, $this->store->find($away)?->status);
    }

    #[Test]
    public function aClientWhoseSecretIsASignedAssertionSignsAFreshOneForEachCall(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $assertion = new ClientAssertion(new Secret(base64_encode(sodium_crypto_sign_secretkey($pair))), 'signing-key-1', 'EdDSA', 'team-1', 'https://provider.test', 120);
        $this->connect();
        $this->provider->refreshes = [new Answer(200, ['access_token' => 'access-2', 'expires_in' => 3600])];

        new Refresher($this->store, $this->cipher, new FixedProviders($this->provider->definition('storage', assertion: $assertion)), $this->provider, new OAuth2ClientConfig(), null)->pass(self::NOW + 3500);

        $sent = $this->provider->posted[0]['client_secret'];
        JWT::$timestamp = self::NOW + 3500;
        $claims = (array) JWT::decode($sent, new Key(base64_encode(sodium_crypto_sign_publickey($pair)), 'EdDSA'));
        JWT::$timestamp = null;

        self::assertSame(['iss' => 'team-1', 'iat' => self::NOW + 3500, 'exp' => self::NOW + 3620, 'aud' => 'https://provider.test', 'sub' => 'the-client'], $claims);
        self::assertStringContainsString('signing-key-1', (string) base64_decode(strtr(explode('.', $sent)[0], '-_', '+/'), true));
        self::assertStringNotContainsString('the-client-secret', $sent);
    }

    private function refresher(): Refresher
    {
        return new Refresher($this->store, $this->cipher, new FixedProviders($this->provider->definition('storage')), $this->provider, new OAuth2ClientConfig(), new ArrayContainer([EventDispatcherInterface::class => $this->events]));
    }

    private function connect(string $owner = 'owner-1', string $account = 'acct-1', string $access = 'access-1', string|null $refresh = 'refresh-1', int|null $expiresIn = 3600, string $scopes = 'files.read'): string
    {
        $tokens = TokenSet::from(new Answer(200, ['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => $expiresIn, 'scope' => $scopes]), self::NOW);

        self::assertNotNull($tokens);

        return $this->connections->connect($owner, 'storage', $account, $tokens, self::NOW);
    }
}
