<?php

declare(strict_types=1);

/**
 * The second step of an identity: turning the app on and off, backup codes, the answers and
 * the door that closes on too many wrong ones.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\SecondStep;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Security\Secret;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Key;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Authentication\CacheSignInCutoff;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DatabaseKnownDeviceStore;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Devices\SignedInDevices;
use PHPdot\Iam\Passkeys\DatabasePasskeyStore;
use PHPdot\Iam\Remember\DatabaseRememberTokenStore;
use PHPdot\Iam\SecondStep\AuthenticatorApp;
use PHPdot\Iam\SecondStep\BackupCodes;
use PHPdot\Iam\SecondStep\DatabaseSecondFactorStore;
use PHPdot\Iam\SecondStep\Event\SecondStepChanged;
use PHPdot\Iam\SecondStep\Event\SecondStepClosed;
use PHPdot\Iam\SecondStep\SecondStep;
use PHPdot\Iam\SecondStep\SecondStepAnswer;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\RecordingDispatcher;
use PHPdot\Iam\Tests\Support\RecordingTracer;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\RateLimiter;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPdot\Totp\Config\TotpConfig;
use PHPdot\Totp\OtpFactory;
use PHPdot\Totp\Secret\Secret as AppSecret;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

final class SecondStepTest extends TestCase
{
    private const string HERE = '01a1d13d-3514-4cba-b6d9-bacef2bba0b2';

    private const string ELSEWHERE = '11111111-1111-4111-8111-111111111111';

    private DatabaseConnection $connection;

    private TickingClock $clock;

    private DatabaseSessionRegistry $sessions;

    private DatabaseRememberTokenStore $tokens;

    private DeviceScope $scope;

    private RecordingDispatcher $events;

    private RecordingTracer $tracer;

    private Crypto $crypto;

    private SecondStep $second;

    protected function setUp(): void
    {
        $config = new IamConfig();
        $this->connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        new IamTables($this->connection, $config)->create();

        $this->clock = new TickingClock();
        $this->sessions = new DatabaseSessionRegistry($this->connection, $config, clock: $this->clock);
        $this->tokens = new DatabaseRememberTokenStore($this->connection, $config);
        $this->scope = new DeviceScope();
        $this->scope->set(new Device(self::HERE, '198.51.100.7', 'A browser', 'Amman', 'JO'));
        $this->events = new RecordingDispatcher();
        $this->tracer = new RecordingTracer();
        $this->crypto = new Crypto(new CryptoConfig(key: Key::generate()));
        $this->second = new SecondStep(
            new DatabaseSecondFactorStore($this->connection, $config),
            new DatabasePasskeyStore($this->connection, $config),
            new AuthenticatorApp(new TotpConfig('Example App')),
            new BackupCodes($this->crypto, $config),
            $this->crypto,
            new RateLimiter(new MemoryLimitStore(fn(): int => $this->clock->at), new RateLimitConfig()),
            new SignedInDevices($this->sessions, $this->tokens, new DatabaseKnownDeviceStore($this->connection, $config), new CacheSignInCutoff(new ArrayCache(fn(): int => $this->clock->at), new IamConfig(), clock: $this->clock), clock: $this->clock),
            $this->scope,
            $config,
            new ArrayContainer([TracerInterface::class => $this->tracer, EventDispatcherInterface::class => $this->events]),
            clock: $this->clock,
        );
    }

    #[Test]
    public function theAppTurnsOnWithItsFirstCodeAndBringsTenBackupCodesShownOnce(): void
    {
        self::assertFalse($this->second->on('ada', 'user'));
        self::assertNull($this->second->waiting('ada', 'user'));
        self::assertNull($this->second->address('ada', 'user', 'ada@example.com'));
        self::assertNull($this->second->turnOn('ada', 'user', '123456'), 'nothing waits');

        self::assertTrue($this->second->begin('ada', 'user'));

        $secret = $this->second->waiting('ada', 'user')?->reveal() ?? '';

        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/D', $secret);
        self::assertStringContainsString('secret=' . $secret, $this->second->address('ada', 'user', 'ada@example.com')?->reveal() ?? '');
        self::assertFalse($this->second->on('ada', 'user'), 'a waiting app is not on');
        self::assertSame(0, $this->rows('iam_totp', 'secret LIKE ?', ['%' . $secret . '%']), 'the secret is kept sealed');
        self::assertNull($this->second->turnOn('ada', 'user', '000000'));
        self::assertFalse($this->second->on('ada', 'user'));

        $codes = $this->second->turnOn('ada', 'user', $this->code($secret));

        self::assertNotNull($codes);
        self::assertCount(10, $codes);

        $shown = array_map(static fn(Secret $code): string => $code->reveal(), $codes);

        self::assertCount(10, array_unique($shown));

        foreach ($shown as $code) {
            self::assertMatchesRegularExpression('/^[a-km-np-z2-9]{5}-[a-km-np-z2-9]{5}$/D', $code);
        }

        $state = $this->second->state('ada', 'user');

        self::assertSame([true, true, $this->clock->at, 10], [$state->on(), $state->app(), $state->appSince, $state->codes]);
        self::assertSame(0, $this->rows('iam_backup_codes', 'code_hash LIKE ?', ['%' . str_replace('-', '', $shown[0]) . '%']), 'a code is kept only as a signature');

        $told = $this->events->events[0] ?? null;

        self::assertInstanceOf(SecondStepChanged::class, $told);
        self::assertSame(['ada', 'user', SecondStepChanged::ON, 10], [$told->identityId, $told->identityType, $told->what, $told->codesLeft]);

        $written = json_encode([$this->events->events, $this->tracer->logs, $codes], JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString($secret, $written);
        self::assertStringNotContainsString($shown[0], $written);
        self::assertFalse($this->second->begin('ada', 'user'), 'an app is already on');
        self::assertNull($this->second->waiting('ada', 'user'));
    }

    #[Test]
    public function aCodeIsTakenOnceAndTheStepJustBeforeIsForgivenButNeverOneAhead(): void
    {
        [$secret] = $this->armed();
        $start = $this->clock->at;

        $this->clock->at = $start + 60;
        self::assertTrue($this->answer($this->code($secret))->right);
        self::assertFalse($this->answer($this->code($secret))->right, 'the same code again');
        self::assertFalse($this->answer($this->code($secret, $start + 30))->right, 'an earlier one');

        $this->clock->at = $start + 125;
        self::assertFalse($this->answer($this->code($secret, $start + 180))->right, 'a code from the next step, a clock running ahead, is not taken');
        self::assertTrue($this->answer($this->code($secret, $start + 90))->right, 'the code of the step just before is');

        $this->clock->at = $start + 300;
        self::assertFalse($this->answer($this->code($secret, $start + 600))->right);
        self::assertFalse($this->answer('abcdef')->right);
    }

    #[Test]
    public function aBackupCodeWorksOnceHoweverItIsTypedAndANewBatchEndsTheOld(): void
    {
        [, $codes] = $this->armed();
        $this->events->events = [];

        $answer = $this->answer(' ' . strtoupper(str_replace('-', '', $codes[0])) . ' ', SecondStep::BACKUP);

        self::assertSame([true, SecondStep::BACKUP], [$answer->right, $answer->kind]);
        self::assertFalse($this->answer($codes[0], SecondStep::BACKUP)->right, 'only once');
        self::assertSame(9, $this->second->state('ada', 'user')->codes);

        $told = $this->events->dispatched()[0] ?? null;

        self::assertInstanceOf(SecondStepChanged::class, $told);
        self::assertSame([SecondStepChanged::CODE_USED, 9], [$told->what, $told->codesLeft]);

        $fresh = array_map(static fn(Secret $code): string => $code->reveal(), $this->second->newCodes('ada', 'user') ?? []);

        self::assertCount(10, $fresh);
        self::assertSame([], array_intersect($fresh, $codes));
        self::assertFalse($this->answer($codes[1], SecondStep::BACKUP)->right, 'the old batch ended');
        self::assertTrue($this->answer($fresh[1], SecondStep::BACKUP)->right);
        self::assertFalse($this->second->answer('eve', 'user', SecondStep::BACKUP, $fresh[2])->right, 'a code is its owner\'s alone');
        self::assertFalse($this->second->answer('ada', 'admin', SecondStep::BACKUP, $fresh[2])->right);
        self::assertNull($this->second->newCodes('eve', 'user'), 'the second step is off for her');
        self::assertFalse($this->answer('', SecondStep::BACKUP)->right);
    }

    #[Test]
    public function wrongAnswersCloseTheDoorEvenToTheRightCodeAndTheOwnerIsToldOnce(): void
    {
        [$secret, $codes] = $this->armed();
        $this->events->events = [];

        for ($try = 1; $try <= 5; $try++) {
            $wrong = $this->answer('000000', $try % 2 === 0 ? SecondStep::BACKUP : SecondStep::APP);

            self::assertSame([false, false, 5 - $try], [$wrong->right, $wrong->closed, $wrong->left], "wrong answer {$try}");
        }

        $this->clock->pass(60);

        foreach ([[SecondStep::APP, $this->code($secret)], [SecondStep::BACKUP, $codes[0]]] as [$kind, $right]) {
            $closed = $this->answer($right, $kind);

            self::assertSame([false, true, 0], [$closed->right, $closed->closed, $closed->left], $kind);
        }

        self::assertSame(10, $this->second->state('ada', 'user')->codes, 'a refused answer is not read: the code is not spent');
        self::assertCount(1, $this->events->events, 'told once, when the door closes');

        $told = $this->events->dispatched()[0];

        self::assertInstanceOf(SecondStepClosed::class, $told);
        self::assertSame(['ada', 'user', SecondStep::APP, false], [$told->identityId, $told->identityType, $told->kind, $told->confirming]);
        self::assertSame(4, $this->second->answer('ada', 'admin', SecondStep::APP, '000000')->left, 'another identity has its own door');

        $this->clock->pass(840);

        self::assertTrue($this->answer($this->code($secret))->right, 'the window ran out');
    }

    #[Test]
    public function aRightAnswerGivesBackOnlyItsOwnAttempt(): void
    {
        [$secret] = $this->armed();

        $this->answer('000000');
        $this->answer('000000');
        $this->clock->pass(30);

        $right = $this->answer($this->code($secret));

        self::assertSame([true, 3], [$right->right, $right->left], 'the two wrong ones stay counted');
        self::assertSame(3, $this->second->left('ada', 'user'));
    }

    #[Test]
    public function wrongAnswersWhileConfirmingAreToldApartFromASignIn(): void
    {
        $this->armed();
        $this->events->events = [];

        for ($tried = 0; $tried < 5; $tried++) {
            self::assertFalse($this->second->answer('ada', 'user', SecondStep::APP, '000000', true)->right);
        }

        self::assertCount(1, $this->events->events);
        self::assertInstanceOf(SecondStepClosed::class, $this->events->dispatched()[0]);
        self::assertTrue($this->events->dispatched()[0]->confirming);
    }

    #[Test]
    public function turningTheSecondStepOnSignsEveryOtherDeviceOut(): void
    {
        $here = $this->sessions->open('ada', 'user', new Device(self::HERE, '198.51.100.7', 'A browser', '', ''), 'token-here', 'password', 7200);
        $there = $this->sessions->open('ada', 'user', new Device(self::ELSEWHERE, '203.0.113.9', 'A phone', '', ''), 'token-there', 'password', 7200);
        $kept = $this->tokens->add('ada', 'user', self::HERE, hash('sha256', 'kept'), $this->clock->at + 86400, $this->clock->at);
        $other = $this->tokens->add('ada', 'user', self::ELSEWHERE, hash('sha256', 'other'), $this->clock->at + 86400, $this->clock->at);
        $this->scope->acting($here, $kept);

        $this->second->begin('ada', 'user');

        self::assertNotNull($this->sessions->stands($there, 'ada', 'user'), 'beginning changes nothing yet');

        $this->second->turnOn('ada', 'user', $this->code($this->second->waiting('ada', 'user')?->reveal() ?? ''));

        self::assertNotNull($this->sessions->stands($here, 'ada', 'user'));
        self::assertNull($this->sessions->stands($there, 'ada', 'user'));
        self::assertSame('second_step_on', $this->sessions->find($there)?->revokedReason);
        self::assertTrue($this->tokens->stands($kept, $this->clock->at));
        self::assertFalse($this->tokens->stands($other, $this->clock->at), 'a remembered device does not walk past the new second step');
        self::assertTrue($this->scope->renewing(), 'this browser\'s session is renewed');
    }

    #[Test]
    public function removingTheAppTurnsTheSecondStepOffAndSignsEveryOtherDeviceOut(): void
    {
        $this->armed();
        $here = $this->sessions->open('ada', 'user', new Device(self::HERE, '198.51.100.7', 'A browser', '', ''), 'token-here', 'remembered', 7200);
        $there = $this->sessions->open('ada', 'user', new Device(self::ELSEWHERE, '203.0.113.9', 'A phone', '', ''), 'token-there', 'remembered', 7200);
        $this->scope = new DeviceScope();
        $this->events->events = [];
        $this->second = $this->rebuilt($here);

        self::assertTrue($this->second->removeApp('ada', 'user'));
        self::assertFalse($this->second->on('ada', 'user'));
        self::assertSame(0, $this->second->state('ada', 'user')->codes);

        $told = $this->events->dispatched()[0] ?? null;

        self::assertInstanceOf(SecondStepChanged::class, $told);
        self::assertSame([SecondStepChanged::OFF, 0], [$told->what, $told->codesLeft]);
        self::assertNotNull($this->sessions->stands($here, 'ada', 'user'));
        self::assertNull($this->sessions->stands($there, 'ada', 'user'));
        self::assertSame('second_step_off', $this->sessions->find($there)?->revokedReason);
        self::assertTrue($this->scope->renewing());
        self::assertNull($this->second->removeApp('ada', 'user'), 'there is none any more');
        self::assertFalse($this->answer('000000')->right);
    }

    #[Test]
    public function removingAnAppThatOnlyWaitedChangesNothingElse(): void
    {
        $there = $this->sessions->open('ada', 'user', new Device(self::ELSEWHERE, '203.0.113.9', 'A phone', '', ''), 'token-there', 'password', 7200);
        $this->second->begin('ada', 'user');

        self::assertFalse($this->second->removeApp('ada', 'user'), 'the second step was never on');
        self::assertNotNull($this->sessions->stands($there, 'ada', 'user'));
        self::assertSame([], $this->events->events);
        self::assertFalse($this->scope->renewing());
    }

    #[Test]
    public function aSecretIsSealedForItsOwnerAlone(): void
    {
        [$secret] = $this->armed();

        $this->second->begin('eve', 'user');
        $this->connection->affectingStatement(
            'UPDATE iam_totp SET secret = (SELECT secret FROM iam_totp WHERE identity_id = ?), confirmed_at = ?, last_used_step = NULL WHERE identity_id = ?',
            ['ada', $this->clock->at, 'eve'],
        );
        $this->clock->pass(30);

        self::assertFalse($this->second->answer('eve', 'user', SecondStep::APP, $this->code($secret))->right, 'a secret moved to another row opens nothing');
        self::assertContains('second_step.secret_unreadable', array_column($this->tracer->logs, 'message'));
        self::assertTrue($this->answer($this->code($secret))->right);
    }

    #[Test]
    public function anEventThatCannotBeRecordedFailsTheSecondStepItBelongsTo(): void
    {
        $this->armed();
        $this->events->fails = true;

        for ($try = 1; $try <= 4; $try++) {
            $this->answer('000000');
        }

        try {
            $this->answer('000000');
            self::fail('the closing of the second step was not told and nobody knew');
        } catch (RuntimeException) {
            self::assertNotContains('second_step.event_failed', array_column($this->tracer->logs, 'message'));
        }
    }

    /**
     * @return array{0: string, 1: list<string>} The secret of ada's app, now on, and her backup codes
     */
    private function armed(): array
    {
        $this->second->begin('ada', 'user');
        $secret = $this->second->waiting('ada', 'user')?->reveal() ?? '';
        $codes = $this->second->turnOn('ada', 'user', $this->code($secret));

        self::assertNotNull($codes);

        return [$secret, array_map(static fn(Secret $code): string => $code->reveal(), $codes)];
    }

    private function answer(string $code, string $kind = SecondStep::APP): SecondStepAnswer
    {
        return $this->second->answer('ada', 'user', $kind, $code);
    }

    private function code(string $secret, int|null $at = null): string
    {
        return new OtpFactory()->totp(AppSecret::fromBase32($secret))->at($at ?? $this->clock->at);
    }

    private function rebuilt(string $session): SecondStep
    {
        $config = new IamConfig();
        $this->scope->set(new Device(self::HERE, '198.51.100.7', 'A browser', 'Amman', 'JO'));
        $this->scope->acting($session, null);

        return new SecondStep(
            new DatabaseSecondFactorStore($this->connection, $config),
            new DatabasePasskeyStore($this->connection, $config),
            new AuthenticatorApp(new TotpConfig('Example App')),
            new BackupCodes($this->crypto, $config),
            $this->crypto,
            new RateLimiter(new MemoryLimitStore(fn(): int => $this->clock->at), new RateLimitConfig()),
            new SignedInDevices($this->sessions, $this->tokens, new DatabaseKnownDeviceStore($this->connection, $config), new CacheSignInCutoff(new ArrayCache(fn(): int => $this->clock->at), new IamConfig(), clock: $this->clock), clock: $this->clock),
            $this->scope,
            $config,
            new ArrayContainer([TracerInterface::class => $this->tracer, EventDispatcherInterface::class => $this->events]),
            clock: $this->clock,
        );
    }

    /**
     * @param list<string> $bindings
     */
    private function rows(string $table, string $where, array $bindings): int
    {
        $found = $this->connection->selectOne("SELECT count(*) AS n FROM {$table} WHERE {$where}", $bindings)['n'] ?? 0;

        return is_numeric($found) ? (int) $found : 0;
    }
}
