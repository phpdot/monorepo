<?php

declare(strict_types=1);

/**
 * Passkeys: kept only from an answer that stands, signing in alone, and answering the second
 * step of their own person only.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Passkeys;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Key;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Authentication\AuthenticationContext;
use PHPdot\Iam\Authentication\AuthenticationEngine;
use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\BackupCodeCredentials;
use PHPdot\Iam\Authentication\CacheSignInCutoff;
use PHPdot\Iam\Authentication\Contract\AuthenticationPolicyInterface;
use PHPdot\Iam\Authentication\Contract\IdentityReconstructorInterface;
use PHPdot\Iam\Authentication\Contract\LoginThrottleInterface;
use PHPdot\Iam\Authentication\PasskeyCredentials;
use PHPdot\Iam\Authentication\PasswordCredentials;
use PHPdot\Iam\Authentication\Requirement;
use PHPdot\Iam\Authentication\RequirementSet;
use PHPdot\Iam\Authentication\Stages\BackupCodeStage;
use PHPdot\Iam\Authentication\Stages\PasskeyStage;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DatabaseKnownDeviceStore;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Devices\SignedInDevices;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Passkeys\DatabasePasskeyStore;
use PHPdot\Iam\Passkeys\Event\PasskeyCounterWentBack;
use PHPdot\Iam\Passkeys\HeldPasskey;
use PHPdot\Iam\Passkeys\PasskeyChallenges;
use PHPdot\Iam\Passkeys\PasskeyRecords;
use PHPdot\Iam\Passkeys\Passkeys;
use PHPdot\Iam\Remember\DatabaseRememberTokenStore;
use PHPdot\Iam\SecondStep\AuthenticatorApp;
use PHPdot\Iam\SecondStep\BackupCodes;
use PHPdot\Iam\SecondStep\Contract\OtherWaysInInterface;
use PHPdot\Iam\SecondStep\DatabaseSecondFactorStore;
use PHPdot\Iam\SecondStep\Event\SecondStepChanged;
use PHPdot\Iam\SecondStep\PasskeyRemoval;
use PHPdot\Iam\SecondStep\SecondStep;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\RecordingDispatcher;
use PHPdot\Iam\Tests\Support\RecordingTracer;
use PHPdot\Iam\Tests\Support\SoftPasskey;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\Iam\Tests\Unit\Authentication\ArraySession;
use PHPdot\Iam\Tests\Unit\Authentication\CountingThrottle;
use PHPdot\Iam\Tests\Unit\Authentication\FakeStage;
use PHPdot\Iam\Tests\Unit\Authentication\MemoryPendingAuthStore;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\RateLimiter;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPdot\Totp\Config\TotpConfig;
use PHPdot\Totp\OtpFactory;
use PHPdot\Totp\Secret\Secret as AppSecret;
use PHPdot\WebAuthn\Exception\WebauthnException;
use PHPdot\WebAuthn\SessionCeremonyStore;
use PHPdot\WebAuthn\WebauthnConfig;
use PHPdot\WebAuthn\WebauthnEngine;
use PHPdot\WebAuthn\WebauthnService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

final class PasskeysTest extends TestCase
{
    private const string HERE = '01a1d13d-3514-4cba-b6d9-bacef2bba0b2';

    private const string ELSEWHERE = '7c0e1c0a-58f4-4a3c-9d53-0d6c8a4f1e11';

    private DatabaseConnection $connection;

    private IamConfig $config;

    private WebauthnConfig $webauthn;

    private WebauthnEngine $library;

    private TickingClock $clock;

    private Crypto $crypto;

    private RateLimiter $limiter;

    private DatabaseSessionRegistry $sessions;

    private DeviceScope $scope;

    private RecordingDispatcher $events;

    private RecordingTracer $tracer;

    private CountingThrottle $throttle;

    private Passkeys $passkeys;

    private SecondStep $second;

    private MemoryPendingAuthStore $waiting;

    private bool $otherWaysIn = true;

    private bool $admitted = true;

    protected function setUp(): void
    {
        $this->config = new IamConfig();
        $this->connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        new IamTables($this->connection, $this->config)->create();

        $this->webauthn = new WebauthnConfig(rpId: SoftPasskey::RP, rpName: 'Example', allowedOrigins: [SoftPasskey::ORIGIN]);
        $this->library = new WebauthnEngine($this->webauthn);
        $this->clock = new TickingClock();
        $this->crypto = new Crypto(new CryptoConfig(key: Key::generate()));
        $this->limiter = new RateLimiter(new MemoryLimitStore(fn(): int => $this->clock->at), new RateLimitConfig());
        $this->sessions = new DatabaseSessionRegistry($this->connection, $this->config, clock: $this->clock);
        $this->events = new RecordingDispatcher();
        $this->tracer = new RecordingTracer();
        $this->throttle = new CountingThrottle();
        $this->browser();
    }

    #[Test]
    public function aPasskeyIsKeptOnlyFromAnAnswerThatStands(): void
    {
        $soft = new SoftPasskey();
        $there = $this->sessions->open('ada', 'user', new Device(self::ELSEWHERE, '203.0.113.9', 'A phone', '', ''), 'token-there', 'password', 7200);
        $here = $this->sessions->open('ada', 'user', new Device(self::HERE, '198.51.100.7', 'A browser', '', ''), 'token-here', 'password', 7200);
        $this->scope->acting($here, null);

        self::assertNull($this->second->addPasskey('ada', 'user', $soft->create('{"challenge":"bm90IGFza2Vk"}')), 'nothing was offered');

        $offer = (string) $this->passkeys->offer('ada', 'user', 'ada@example.com', 'Ada');

        self::assertSame([SoftPasskey::RP, 'ada@example.com', 'Ada', 'required', 'required'], [self::dig($offer, 'rp', 'id'), self::dig($offer, 'user', 'name'), self::dig($offer, 'user', 'displayName'), self::dig($offer, 'authenticatorSelection', 'userVerification'), self::dig($offer, 'authenticatorSelection', 'residentKey')]);
        $handle = self::dig($offer, 'user', 'id');
        self::assertIsString($handle);
        self::assertStringNotContainsString('ada@example.com', (string) base64_decode(strtr($handle, '-_', '+/'), true), 'the handle is the identity, not the address');
        self::assertNull($this->second->addPasskey('eve', 'user', $soft->create($offer)), 'an offer is its own person\'s');
        self::assertNull($this->second->addPasskey('ada', 'user', $soft->create($offer)), 'and was spent by being answered');

        foreach ([
            'no user verification' => static fn(string $offer): string => $soft->create($offer, false),
            'another origin' => static fn(string $offer): string => $soft->create($offer, true, 'https://evil.test'),
            'not an answer' => static fn(string $offer): string => 'nothing',
        ] as $what => $answers) {
            self::assertNull($this->second->addPasskey('ada', 'user', $answers((string) $this->passkeys->offer('ada', 'user', 'ada@example.com'))), $what);
        }

        self::assertFalse($this->second->on('ada', 'user'));
        self::assertNotNull($this->sessions->stands($there, 'ada', 'user'), 'nothing changed yet');

        $added = $this->second->addPasskey('ada', 'user', $soft->create((string) $this->passkeys->offer('ada', 'user', 'ada@example.com')), '  My laptop  ');

        self::assertNotNull($added);
        self::assertCount(10, $added['codes'], 'the first passkey brings the backup codes, shown this once');
        self::assertTrue($this->second->on('ada', 'user'));
        self::assertSame([1, 10], [$this->second->state('ada', 'user')->passkeys, $this->second->state('ada', 'user')->codes]);
        self::assertSame([[$added['id'], 'My laptop', null, false]], array_map(static fn(HeldPasskey $held): array => [$held->id, $held->name, $held->usedAt, $held->synced], $this->passkeys->held('ada', 'user')));
        self::assertNull($this->sessions->stands($there, 'ada', 'user'), 'turning the second step on signs every other device out');
        self::assertSame('second_step_on', $this->sessions->find($there)?->revokedReason);
        self::assertNotNull($this->sessions->stands($here, 'ada', 'user'));
        self::assertSame(SecondStepChanged::PASSKEY_ADDED, $this->changed()?->what);

        $again = (string) $this->passkeys->offer('ada', 'user', 'ada@example.com');

        self::assertSame($soft->credential(), self::dig($again, 'excludeCredentials', '0', 'id'), 'the browser is told what the person already holds');
        self::assertNull($this->second->addPasskey('ada', 'user', $soft->create($again)), 'held already');
        self::assertNull($this->second->addPasskey('eve', 'user', $soft->create((string) $this->passkeys->offer('eve', 'user', 'eve@example.com'))), 'by anyone');

        $this->clock->pass(1);
        $second = $this->second->addPasskey('ada', 'user', new SoftPasskey()->create((string) $this->passkeys->offer('ada', 'user', 'ada@example.com')));

        self::assertNotNull($second);
        self::assertSame([], $second['codes'], 'the codes are not shown again');
        self::assertSame(PasskeyRecords::NAME, $this->passkeys->held('ada', 'user')[1]->name);
        self::assertTrue($this->passkeys->rename('ada', 'user', $second['id'], 'A key'));
        self::assertSame([false, false, false], [$this->passkeys->rename('ada', 'user', $second['id'], '  '), $this->passkeys->rename('ada', 'user', $second['id'], str_repeat('x', 101)), $this->passkeys->rename('eve', 'user', $second['id'], 'Mine')]);
        self::assertSame('A key', $this->passkeys->held('ada', 'user')[1]->name);
        self::assertNull($this->passkeys->offer(str_repeat('a', 80), 'user', 'long@example.com'), 'an identity that does not fit in a handle holds no passkey');
    }

    #[Test]
    public function aPasskeyAloneSignsInAndAnAnswerIsNeverTakenTwice(): void
    {
        $soft = $this->holder('ada');
        $this->browser();
        $engine = $this->engine();
        $options = $this->passkeys->ask();

        self::assertSame([SoftPasskey::RP, 'required', null], [self::dig($options, 'rpId'), self::dig($options, 'userVerification'), self::dig($options, 'allowCredentials', '0')]);

        $answer = $soft->get($options);
        $entered = $engine->attempt(new PasskeyCredentials($answer));

        self::assertTrue($entered->isAuthenticated(), 'no second step and no mailed code follow a passkey');
        self::assertSame(['ada', 'user'], [$entered->identity?->id(), $entered->identity?->type()]);
        self::assertNull($this->waiting->get());
        self::assertSame([LoginThrottleInterface::NO_ACCOUNT], $this->throttle->cleared, 'counted for its address alone, and taken back');
        self::assertSame($this->clock->at, $this->passkeys->held('ada', 'user')[0]->usedAt);

        $this->browser();
        $engine = $this->engine();
        $stranger = new SoftPasskey();
        $stale = $this->passkeys->ask();

        foreach ([
            'the same answer again' => static fn(string $options): string => $answer,
            'an answer over a challenge asked before' => static fn(string $options): string => $soft->get($stale),
            'no user verification' => static fn(string $options): string => $soft->get($options, false),
            'another origin' => static fn(string $options): string => $soft->get($options, true, 'https://evil.test'),
            'a passkey nobody holds' => static fn(string $options): string => $stranger->get($options),
            'not an answer' => static fn(string $options): string => 'nothing',
        ] as $what => $answers) {
            $refused = $engine->attempt(new PasskeyCredentials($answers($this->passkeys->ask())));

            self::assertSame('passkey_failed', $refused->reason, $what);
            self::assertNull($refused->identity, $what);
        }

        $late = $soft->get($this->passkeys->ask());
        $this->passkeys->ask();

        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($late))->reason, 'only the last ask can be answered');
        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($soft->get('{"challenge":"bm90IGFza2Vk"}')))->reason, 'a challenge nobody asked');
        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask('ada', 'user'))))->reason, 'an ask for a second step does not sign in');
        self::assertSame([LoginThrottleInterface::NO_ACCOUNT], $this->throttle->cleared);
        self::assertStringNotContainsString($soft->credential(), json_encode($this->tracer->logs, JSON_THROW_ON_ERROR));

        $this->admitted = false;

        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask())))->reason, 'a person no longer admitted');

        $this->admitted = true;

        self::assertTrue($engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask())))->isAuthenticated());
    }

    #[Test]
    public function aCounterNeverGoesBackAndAPasskeyThatKeepsNoneStillWorks(): void
    {
        $soft = $this->holder('ada');
        $synced = new SoftPasskey(false);
        $this->clock->pass(1);
        $this->second->addPasskey('ada', 'user', $synced->create((string) $this->passkeys->offer('ada', 'user', 'ada@example.com')));
        $this->browser();
        $engine = $this->engine();

        foreach ([$synced, $synced, $soft, $soft] as $one) {
            self::assertTrue($engine->attempt(new PasskeyCredentials($one->get($this->passkeys->ask())))->isAuthenticated());
        }

        self::assertSame(2, $this->counter($soft));

        foreach ([0, 1] as $back) {
            $soft->counter = $back;

            self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask())))->reason);
        }

        $told = array_values(array_filter($this->events->events, static fn(object $event): bool => $event instanceof PasskeyCounterWentBack));

        self::assertCount(2, $told, 'each is told, so the application can record it');
        self::assertSame(['ada', 'user', $this->passkeys->held('ada', 'user')[0]->id], [$told[0]->identityId, $told[0]->identityType, $told[0]->passkeyId]);
        self::assertSame(2, $this->counter($soft), 'nothing is kept from an answer that went back');

        $this->events->fails = true;
        $soft->counter = 0;

        try {
            $engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask())));
            self::fail('a copied passkey was met and the event was lost without a word');
        } catch (RuntimeException) {
            self::assertNotContains('passkey.event_failed', array_column($this->tracer->logs, 'message'));
        }

        $soft->counter = 2;

        self::assertTrue($engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask())))->isAuthenticated(), 'the real one goes on');
    }

    #[Test]
    public function aPasskeyAnswersTheSecondStepOfItsOwnPersonOnly(): void
    {
        $soft = $this->holder('ada');
        $hers = $this->holder('eve');
        $this->browser();
        $engine = $this->engine();

        $result = $engine->attempt(new PasswordCredentials('ada@example.com', 'pw'));

        self::assertTrue($result->isPending());
        self::assertSame([SecondStep::PASSKEY, SecondStep::BACKUP], $this->waiting->get()?->current()->factors());

        $options = $this->passkeys->ask('ada', 'user');

        self::assertSame($soft->credential(), self::dig($options, 'allowCredentials', '0', 'id'));
        self::assertNull(self::dig($options, 'allowCredentials', '1'));
        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($hers->get($options)))->reason, 'another person\'s passkey');
        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($soft->get($options)))->reason, 'the ask was spent by the wrong answer');
        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask())))->reason, 'an ask to sign in does not answer a second step');
        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($hers->get($this->passkeys->ask('eve', 'user'))))->reason, 'nor an ask about somebody else');
        self::assertNotNull($this->waiting->get());
        self::assertSame(1, $this->second->left('ada', 'user'));

        $this->clock->pass(900);
        $this->browser();
        $engine = $this->engine();
        $engine->attempt(new PasswordCredentials('ada@example.com', 'pw'));
        self::assertSame(['password'], $this->waiting->get()?->provenFactors, 'with the passkey the caller knows the sign-in was password+passkey');
        $entered = $engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask('ada', 'user'))));

        self::assertTrue($entered->isAuthenticated());
        self::assertSame('ada', $entered->identity?->id());
        self::assertSame(5, $this->second->left('ada', 'user'), 'a right answer gives its attempt back');

        $this->browser();
        $engine = $this->engine();
        $engine->attempt(new PasswordCredentials('ada@example.com', 'pw'));

        for ($try = 1; $try <= 3; $try++) {
            self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($hers->get($this->passkeys->ask('ada', 'user'))))->reason);
        }

        for ($try = 1; $try <= 2; $try++) {
            self::assertSame('second_step_wrong', $engine->attempt(new BackupCodeCredentials('aaaaa-aaaaa'))->reason);
        }

        $this->browser();
        $engine = $this->engine();
        $engine->attempt(new PasswordCredentials('ada@example.com', 'pw'));

        self::assertSame('second_step_closed', $engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask('ada', 'user'))))->reason, 'wrong passkeys and wrong codes are one count, and past it even the right passkey waits');
    }

    #[Test]
    public function anAnswerThatNamesOnePasskeyAndIsSignedByAnotherProvesNobody(): void
    {
        $soft = $this->holder('ada');
        $hers = $this->holder('eve');
        $this->browser();
        $engine = $this->engine();
        $forged = fn(string $options): string => json_encode(['id' => $soft->credential()] + (array) json_decode($hers->get($options), true), JSON_THROW_ON_ERROR);

        $first = $engine->attempt(new PasskeyCredentials($forged($this->passkeys->ask())));

        self::assertSame('passkey_failed', $first->reason, 'named as Ada\'s, signed by Eve\'s');
        self::assertNull($first->identity);

        $engine->attempt(new PasswordCredentials('ada@example.com', 'pw'));
        $second = $engine->attempt(new PasskeyCredentials($forged($this->passkeys->ask('ada', 'user'))));

        self::assertSame('passkey_failed', $second->reason, 'nor at Ada\'s second step, where her passkey\'s id is handed out');
        self::assertNull($second->identity);
        self::assertNull($this->passkeys->held('ada', 'user')[0]->usedAt);
    }

    #[Test]
    public function aPasskeyRemovedWhileItsAnswerIsBeingCheckedIsNotKeptAgain(): void
    {
        $soft = $this->holder('ada');
        $store = new DatabasePasskeyStore($this->connection, $this->config);
        $records = new PasskeyRecords($store, $this->clock);
        $record = (string) $records->findByCredentialId($soft->credential());

        self::assertTrue($store->remove('ada', 'user', $this->passkeys->held('ada', 'user')[0]->id, $this->clock->at, false));

        try {
            $records->save($soft->credential(), $record, (string) PasskeyRecords::handle('ada', 'user'));
            self::fail('only a passkey being added is ever kept for the first time');
        } catch (WebauthnException) {
            self::assertSame(0, $store->count('ada', 'user'));
            self::assertNull($store->found($soft->credential()));
        }

        self::assertNotNull($this->second->addPasskey('ada', 'user', $soft->create((string) $this->passkeys->offer('ada', 'user', 'ada@example.com'))), 'its person may still add it again');
    }

    #[Test]
    public function aPasskeyProvesWhoeverHoldsItInTheStoreWhateverItsRecordSays(): void
    {
        $soft = $this->holder('ada');
        $this->connection->affectingStatement('UPDATE iam_passkeys SET identity_key = ?, identity_id = ? WHERE live_key = ?', [hash('sha256', "user\0bob"), 'bob', hash('sha256', $soft->credential())]);
        $this->browser();

        $entered = $this->engine()->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask())));

        self::assertSame('bob', $entered->identity?->id(), 'so rows carried over from another system keep working under the identity they are given');
    }

    #[Test]
    public function aPasskeyAloneWhileASignInWaitsInTheSameBrowserNeedsTheWaitingOneDroppedFirst(): void
    {
        $soft = $this->holder('ada');
        $this->browser();
        $engine = $this->engine();
        $engine->attempt(new PasswordCredentials('ada@example.com', 'pw'));

        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask())))->reason, 'while a sign-in waits, an answer is its second step\'s');
        self::assertNotNull($this->waiting->get());

        $this->waiting->clear();

        self::assertTrue($engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask())))->isAuthenticated());
    }

    #[Test]
    public function anAppAndPasskeysKeepTheSecondStepOnTogether(): void
    {
        $this->holder('ada');
        $passkey = $this->passkeys->held('ada', 'user')[0]->id;
        $there = $this->sessions->open('ada', 'user', new Device(self::ELSEWHERE, '203.0.113.9', 'A phone', '', ''), 'token-there', 'password', 7200);
        $here = $this->sessions->open('ada', 'user', new Device(self::HERE, '198.51.100.7', 'A browser', '', ''), 'token-here', 'password', 7200);
        $this->scope->acting($here, null);

        $this->second->begin('ada', 'user');
        $secret = $this->second->waiting('ada', 'user')?->reveal() ?? '';
        $codes = $this->second->turnOn('ada', 'user', new OtpFactory()->totp(AppSecret::fromBase32($secret))->at($this->clock->at));

        self::assertSame([], $codes, 'the step was on already: the codes are not made again');
        self::assertNotNull($this->sessions->stands($there, 'ada', 'user'), 'and nobody is signed out');
        self::assertSame([true, 1, 10], [$this->second->state('ada', 'user')->app(), $this->second->state('ada', 'user')->passkeys, $this->second->state('ada', 'user')->codes]);

        self::assertFalse($this->second->removeApp('ada', 'user'), 'a passkey is left: still on');
        self::assertTrue($this->second->on('ada', 'user'));
        self::assertSame(10, $this->second->state('ada', 'user')->codes);
        self::assertNotNull($this->sessions->stands($there, 'ada', 'user'));

        $this->clock->pass(60);
        $this->second->begin('ada', 'user');
        $secret = $this->second->waiting('ada', 'user')?->reveal() ?? '';
        $this->second->turnOn('ada', 'user', new OtpFactory()->totp(AppSecret::fromBase32($secret))->at($this->clock->at));
        $this->otherWaysIn = false;

        self::assertSame(PasskeyRemoval::LAST_WAY_IN, $this->second->removePasskey('ada', 'user', $passkey), 'an app is a second step, not a way in');

        $this->otherWaysIn = true;

        self::assertSame(PasskeyRemoval::REMOVED, $this->second->removePasskey('ada', 'user', $passkey), 'the app is left: still on');
        self::assertTrue($this->second->on('ada', 'user'));
        self::assertSame(10, $this->second->state('ada', 'user')->codes);
        self::assertNotNull($this->sessions->stands($there, 'ada', 'user'));
        self::assertTrue($this->second->removeApp('ada', 'user'), 'now nothing is left');
        self::assertNull($this->sessions->stands($there, 'ada', 'user'));
    }

    #[Test]
    public function removingTheLastPasskeyTurnsTheSecondStepOffButTheLastWayInStays(): void
    {
        $this->holder('ada');
        $first = $this->passkeys->held('ada', 'user')[0]->id;
        $there = $this->sessions->open('ada', 'user', new Device(self::ELSEWHERE, '203.0.113.9', 'A phone', '', ''), 'token-there', 'password', 7200);
        $here = $this->sessions->open('ada', 'user', new Device(self::HERE, '198.51.100.7', 'A browser', '', ''), 'token-here', 'password', 7200);
        $this->scope->acting($here, null);
        $second = $this->second->addPasskey('ada', 'user', new SoftPasskey()->create((string) $this->passkeys->offer('ada', 'user', 'ada@example.com')));
        self::assertNotNull($second);
        $this->otherWaysIn = false;

        self::assertSame(PasskeyRemoval::REMOVED, $this->second->removePasskey('ada', 'user', $second['id']), 'another passkey is left');
        self::assertSame(SecondStepChanged::PASSKEY_REMOVED, $this->changed()?->what);
        self::assertTrue($this->second->on('ada', 'user'));
        self::assertNotNull($this->sessions->stands($there, 'ada', 'user'));
        self::assertSame(PasskeyRemoval::NO_SUCH_PASSKEY, $this->second->removePasskey('ada', 'user', $second['id']));
        self::assertSame(PasskeyRemoval::NO_SUCH_PASSKEY, $this->second->removePasskey('eve', 'user', $first));
        self::assertSame(PasskeyRemoval::NO_SUCH_PASSKEY, $this->second->removePasskey('ada', 'user', 'not-an-id'));

        self::assertSame(PasskeyRemoval::LAST_WAY_IN, $this->second->removePasskey('ada', 'user', $first), 'nothing else lets this person in');
        self::assertSame([1, 10], [$this->second->state('ada', 'user')->passkeys, $this->second->state('ada', 'user')->codes]);

        $this->otherWaysIn = true;

        self::assertSame(PasskeyRemoval::TURNED_OFF, $this->second->removePasskey('ada', 'user', $first));
        self::assertFalse($this->second->on('ada', 'user'));
        self::assertSame(0, $this->second->state('ada', 'user')->codes, 'the backup codes end with the second step');
        self::assertSame(SecondStepChanged::OFF, $this->changed()?->what);
        self::assertNull($this->sessions->stands($there, 'ada', 'user'));
        self::assertSame('second_step_off', $this->sessions->find($there)?->revokedReason);
        self::assertNotNull($this->sessions->stands($here, 'ada', 'user'));
        self::assertTrue($this->engine()->attempt(new PasswordCredentials('ada@example.com', 'pw'))->isAuthenticated(), 'the password alone signs in again');
    }

    #[Test]
    public function withNobodyToAskTheLastPasskeyIsRemovedAndWithoutPasskeysBoundOneAnswersNothing(): void
    {
        $soft = $this->holder('ada');
        $this->browser(bound: false);
        $engine = $this->engine();
        $engine->attempt(new PasswordCredentials('ada@example.com', 'pw'));

        self::assertSame('passkey_failed', $engine->attempt(new PasskeyCredentials($soft->get($this->passkeys->ask('ada', 'user'))))->reason, 'the second step cannot prove a passkey it was given no service for');
        self::assertNull($this->second->addPasskey('ada', 'user', new SoftPasskey()->create((string) $this->passkeys->offer('ada', 'user', 'ada@example.com'))));
        self::assertSame(PasskeyRemoval::TURNED_OFF, $this->second->removePasskey('ada', 'user', $this->passkeys->held('ada', 'user')[0]->id), 'no OtherWaysInInterface is bound, so nothing is asked');
    }

    #[Test]
    public function whereThePasskeyServiceIsListedButCannotBeBuiltThePasskeyAnswersNothingAndTheRestGoesOn(): void
    {
        $soft = $this->holder('ada');
        $codes = $this->second->newCodes('ada', 'user') ?? [];
        $unbuildable = new class implements ContainerInterface {
            public function get(string $id): never
            {
                throw new class ("{$id} needs a package that is not installed.") extends RuntimeException implements ContainerExceptionInterface {};
            }

            public function has(string $id): bool
            {
                return $id === Passkeys::class;
            }
        };
        $second = new SecondStep(
            new DatabaseSecondFactorStore($this->connection, $this->config),
            new DatabasePasskeyStore($this->connection, $this->config),
            new AuthenticatorApp(new TotpConfig()),
            new BackupCodes($this->crypto, $this->config),
            $this->crypto,
            $this->limiter,
            new SignedInDevices($this->sessions, new DatabaseRememberTokenStore($this->connection, $this->config), new DatabaseKnownDeviceStore($this->connection, $this->config), new CacheSignInCutoff(new ArrayCache(fn(): int => $this->clock->at), $this->config, clock: $this->clock), clock: $this->clock),
            $this->scope,
            $this->config,
            $unbuildable,
            clock: $this->clock,
        );

        $answer = $second->answer('ada', 'user', SecondStep::PASSKEY, $soft->get($this->passkeys->ask('ada', 'user')));

        self::assertFalse($answer->right, 'wrong, not an error');
        self::assertNull($second->addPasskey('ada', 'user', new SoftPasskey()->create((string) $this->passkeys->offer('ada', 'user', 'ada@example.com'))));
        self::assertTrue($second->answer('ada', 'user', SecondStep::BACKUP, $codes[0]->reveal())->right, 'a backup code still answers');
    }

    /**
     * A fresh browser: its own session, and so its own asks and waiting sign-in.
     */
    private function browser(bool $bound = true): void
    {
        $session = new ArraySession();
        $store = new DatabasePasskeyStore($this->connection, $this->config);
        $records = new PasskeyRecords($store, $this->clock);
        $otherWaysIn = &$this->otherWaysIn;
        $entries = [TracerInterface::class => $this->tracer, EventDispatcherInterface::class => $this->events];

        $this->passkeys = new Passkeys(
            $store,
            new WebauthnService($this->library, $this->webauthn, $records, new SessionCeremonyStore($session, $this->webauthn, $this->clock)),
            $records,
            new PasskeyChallenges($session, $this->webauthn, $this->clock),
            new ArrayContainer($entries),
        );

        if ($bound) {
            $entries[Passkeys::class] = $this->passkeys;
            $entries[OtherWaysInInterface::class] = new class ($otherWaysIn) implements OtherWaysInInterface {
                public function __construct(private bool &$answer) {}

                public function has(string $identityId, string $identityType): bool
                {
                    return $this->answer;
                }
            };
        }

        $this->scope = new DeviceScope();
        $this->scope->set(new Device(self::HERE, '198.51.100.7', 'A browser', '', ''));
        $this->waiting = new MemoryPendingAuthStore();
        $this->second = new SecondStep(
            new DatabaseSecondFactorStore($this->connection, $this->config),
            $store,
            new AuthenticatorApp(new TotpConfig()),
            new BackupCodes($this->crypto, $this->config),
            $this->crypto,
            $this->limiter,
            new SignedInDevices($this->sessions, new DatabaseRememberTokenStore($this->connection, $this->config), new DatabaseKnownDeviceStore($this->connection, $this->config), new CacheSignInCutoff(new ArrayCache(fn(): int => $this->clock->at), $this->config, clock: $this->clock), clock: $this->clock),
            $this->scope,
            $this->config,
            new ArrayContainer($entries),
            clock: $this->clock,
        );
    }

    /**
     * @return SoftPasskey An authenticator whose passkey the person now holds
     */
    private function holder(string $who): SoftPasskey
    {
        $soft = new SoftPasskey();

        self::assertNotNull($this->second->addPasskey($who, 'user', $soft->create((string) $this->passkeys->offer($who, 'user', $who . '@example.com'))));

        return $soft;
    }

    private function engine(): AuthenticationEngine
    {
        $second = $this->second;
        $admitted = &$this->admitted;
        $policy = new class ($second) implements AuthenticationPolicyInterface {
            public function __construct(private SecondStep $second) {}

            public function requirementsFor(AuthenticationContext $context): RequirementSet
            {
                $answered = array_intersect([SecondStep::PASSKEY, SecondStep::BACKUP], $context->completedFactors) !== [];

                return $answered || !$this->second->on((string) $context->identity->id(), $context->identity->type())
                    ? RequirementSet::none()
                    : new RequirementSet([Requirement::anyOf(SecondStep::PASSKEY, SecondStep::BACKUP)]);
            }
        };
        $identities = new class ($admitted) implements IdentityReconstructorInterface {
            public function __construct(private bool &$admitted) {}

            public function reconstruct(int|string|null $id, string $type): null|IdentityInterface
            {
                return $this->admitted && is_string($id) && $type === 'user' ? new UserIdentity($id) : null;
            }
        };

        return new AuthenticationEngine(
            [
                new FakeStage('password', PasswordCredentials::class, static fn(): AuthenticationResult => AuthenticationResult::authenticated(new UserIdentity('ada'))),
                new PasskeyStage($this->waiting, $this->passkeys, $second, $identities),
                new BackupCodeStage($this->waiting, $second),
            ],
            $policy,
            $this->waiting,
            $this->clock,
            300,
            $this->throttle,
            10,
        );
    }

    private function changed(): SecondStepChanged|null
    {
        $changes = array_values(array_filter($this->events->events, static fn(object $event): bool => $event instanceof SecondStepChanged));

        return $changes === [] ? null : $changes[count($changes) - 1];
    }

    private function counter(SoftPasskey $soft): int
    {
        $found = $this->connection->selectOne('SELECT counter FROM iam_passkeys WHERE live_key = ?', [hash('sha256', $soft->credential())])['counter'] ?? null;

        return is_numeric($found) ? (int) $found : -1;
    }

    private static function dig(string $json, string ...$path): mixed
    {
        $value = json_decode($json, true);

        foreach ($path as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }
}
