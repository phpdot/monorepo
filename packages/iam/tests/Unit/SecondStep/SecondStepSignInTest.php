<?php

declare(strict_types=1);

/**
 * A sign-in that is followed by the second step, through the engine: the paths a person can
 * take from the right password to signed in, or to starting over.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\SecondStep;

use PHPdot\Contracts\Security\Secret;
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
use PHPdot\Iam\Authentication\Contract\PendingAuthStoreInterface;
use PHPdot\Iam\Authentication\NullThrottle;
use PHPdot\Iam\Authentication\PasswordCredentials;
use PHPdot\Iam\Authentication\PendingAuth;
use PHPdot\Iam\Authentication\Requirement;
use PHPdot\Iam\Authentication\RequirementSet;
use PHPdot\Iam\Authentication\SessionPendingAuthStore;
use PHPdot\Iam\Authentication\SignInThrottle;
use PHPdot\Iam\Authentication\Stages\BackupCodeStage;
use PHPdot\Iam\Authentication\Stages\TotpStage;
use PHPdot\Iam\Authentication\TotpCredentials;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DatabaseKnownDeviceStore;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Devices\SignedInDevices;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Request\WebRequestDetails;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Passkeys\DatabasePasskeyStore;
use PHPdot\Iam\Remember\DatabaseRememberTokenStore;
use PHPdot\Iam\SecondStep\AuthenticatorApp;
use PHPdot\Iam\SecondStep\BackupCodes;
use PHPdot\Iam\SecondStep\DatabaseSecondFactorStore;
use PHPdot\Iam\SecondStep\SecondStep;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\Iam\Tests\Unit\Authentication\ArraySession;
use PHPdot\Iam\Tests\Unit\Authentication\EmailCredentials;
use PHPdot\Iam\Tests\Unit\Authentication\FakeStage;
use PHPdot\Iam\Tests\Unit\Authentication\MemoryPendingAuthStore;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\RateLimiter;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPdot\Totp\Config\TotpConfig;
use PHPdot\Totp\OtpFactory;
use PHPdot\Totp\Secret\Secret as AppSecret;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SecondStepSignInTest extends TestCase
{
    private TickingClock $clock;

    private SecondStep $second;

    private CacheSignInCutoff $cutoff;

    private SignedInDevices $devices;

    private string $secret = '';

    /**
     * @var list<string>
     */
    private array $codes = [];

    protected function setUp(): void
    {
        $config = new IamConfig();
        $connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        new IamTables($connection, $config)->create();

        $this->clock = new TickingClock();
        $crypto = new Crypto(new CryptoConfig(key: Key::generate()));
        $this->cutoff = new CacheSignInCutoff(new ArrayCache(fn(): int => $this->clock->at), $config, clock: $this->clock);
        $this->devices = new SignedInDevices(new DatabaseSessionRegistry($connection, $config, clock: $this->clock), new DatabaseRememberTokenStore($connection, $config), new DatabaseKnownDeviceStore($connection, $config), $this->cutoff, clock: $this->clock);
        $scope = new DeviceScope();
        $scope->set(new Device('01a1d13d-3514-4cba-b6d9-bacef2bba0b2', '198.51.100.7', 'A browser', '', ''));
        $this->second = new SecondStep(
            new DatabaseSecondFactorStore($connection, $config),
            new DatabasePasskeyStore($connection, $config),
            new AuthenticatorApp(new TotpConfig('Example App')),
            new BackupCodes($crypto, $config),
            $crypto,
            new RateLimiter(new MemoryLimitStore(fn(): int => $this->clock->at), new RateLimitConfig()),
            $this->devices,
            $scope,
            $config,
            null,
            clock: $this->clock,
        );

        $this->second->begin('alice', 'user');
        $this->secret = $this->second->waiting('alice', 'user')?->reveal() ?? '';
        $this->codes = array_map(static fn(Secret $code): string => $code->reveal(), $this->second->turnOn('alice', 'user', $this->code()) ?? []);
        $this->clock->pass(30);
    }

    #[Test]
    public function aRightPasswordAloneIsNotEnoughOnceTheSecondStepIsOn(): void
    {
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine($store);

        $result = $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($result->isPending());
        self::assertSame(['totp', 'backup'], $store->get()?->current()->factors());
        self::assertSame(['password'], $store->get()->provenFactors);

        $this->second->removeApp('alice', 'user');

        self::assertTrue($this->engine(new MemoryPendingAuthStore())->attempt(new PasswordCredentials('alice', 'pw'))->isAuthenticated(), 'and it is, once the second step is off');
    }

    #[Test]
    public function theSecondStepIsAnsweredWithTheAppOrABackupCodeAndTheCallerKnowsWhich(): void
    {
        foreach ([[new TotpCredentials($this->code()), 'password+totp'], [new BackupCodeCredentials($this->codes[0]), 'password+backup']] as [$answer, $via]) {
            $store = new MemoryPendingAuthStore();
            $engine = $this->engine($store);
            $engine->attempt(new PasswordCredentials('alice', 'pw'));

            $proven = $store->get()->provenFactors ?? [];
            $result = $engine->attempt($answer);

            self::assertTrue($result->isAuthenticated(), $via);
            self::assertSame('alice', $result->identity?->id());
            self::assertNull($store->get());
            self::assertSame($via, implode('+', [...$proven, $answer instanceof TotpCredentials ? SecondStep::APP : SecondStep::BACKUP]));
        }
    }

    #[Test]
    public function aWaitingSignInTakesFiveTriesAndTheFifthWrongOneEndsIt(): void
    {
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine($store);
        $engine->attempt(new PasswordCredentials('alice', 'pw'));

        for ($try = 1; $try <= 4; $try++) {
            $wrong = $engine->attempt($try % 2 === 0 ? new BackupCodeCredentials('aaaaa-aaaaa') : new TotpCredentials('000000'));

            self::assertSame('second_step_wrong', $wrong->reason);
            self::assertSame($try, $store->get()?->tries);
        }

        self::assertSame('second_step_wrong', $engine->attempt(new TotpCredentials('000000'))->reason);
        self::assertNull($store->get(), 'the fifth wrong answer: the sign-in starts over');
        self::assertSame('nothing_pending', $engine->attempt(new TotpCredentials($this->code()))->reason, 'the right code alone signs nobody in');
    }

    #[Test]
    public function aRightAnswerWithinTheTriesSignsIn(): void
    {
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine($store);
        $engine->attempt(new PasswordCredentials('alice', 'pw'), ['shown' => 'ada@work.example.com']);
        $engine->attempt(new TotpCredentials('000000'));
        $engine->attempt(new BackupCodeCredentials('aaaaa-aaaaa'));

        self::assertSame(['shown' => 'ada@work.example.com'], $store->get()?->attributes, 'the waiting sign-in keeps what it was begun with');
        self::assertTrue($engine->attempt(new TotpCredentials($this->code()))->isAuthenticated());
        self::assertSame('nothing_pending', $engine->attempt(new TotpCredentials($this->code()))->reason, 'a sign-in that finished answers nothing more');
        self::assertSame(3, $this->second->left('alice', 'user'), 'the two wrong answers stay counted for the person');
    }

    #[Test]
    public function thePersonsDoorClosesAcrossBrowsersEvenToTheRightCode(): void
    {
        foreach ([3, 2] as $wrongs) {
            $browser = new MemoryPendingAuthStore();
            $engine = $this->engine($browser);
            $engine->attempt(new PasswordCredentials('alice', 'pw'));

            for ($try = 1; $try <= $wrongs; $try++) {
                self::assertSame('second_step_wrong', $engine->attempt(new TotpCredentials('000000'))->reason);
            }
        }

        $store = new MemoryPendingAuthStore();
        $engine = $this->engine($store);
        $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertSame('second_step_closed', $engine->attempt(new TotpCredentials($this->code()))->reason);
        self::assertSame('second_step_closed', $engine->attempt(new BackupCodeCredentials($this->codes[0]))->reason);
        self::assertSame(2, $store->get()?->tries, 'a refused answer still spends one of the waiting sign-in\'s tries');
        self::assertSame(10, $this->second->state('alice', 'user')->codes, 'and is not read');

        $this->clock->pass(900);

        $fresh = $this->engine(new MemoryPendingAuthStore());
        $fresh->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($fresh->attempt(new TotpCredentials($this->code()))->isAuthenticated());
    }

    #[Test]
    public function withNothingWaitingAnAnswerIsNeitherReadNorCounted(): void
    {
        $engine = $this->engine(new MemoryPendingAuthStore());

        self::assertSame('nothing_pending', $engine->attempt(new TotpCredentials($this->code()))->reason);
        self::assertSame('nothing_pending', $engine->attempt(new BackupCodeCredentials($this->codes[0]))->reason);
        self::assertSame(5, $this->second->left('alice', 'user'));
        self::assertSame(10, $this->second->state('alice', 'user')->codes);
    }

    #[Test]
    public function aPersonNoLongerAdmittedHasNoWaitingSignIn(): void
    {
        $admitted = true;
        $reconstructor = new class ($admitted) implements IdentityReconstructorInterface {
            public function __construct(private bool &$admitted) {}

            public function reconstruct(int|string|null $id, string $type): null|IdentityInterface
            {
                return $this->admitted && $type === 'user' ? new UserIdentity((string) $id) : null;
            }
        };
        $store = new SessionPendingAuthStore(new ArraySession(), $reconstructor);
        $engine = $this->engine($store);

        self::assertTrue($engine->attempt(new PasswordCredentials('alice', 'pw'))->isPending());

        $admitted = false;

        self::assertSame('nothing_pending', $engine->attempt(new TotpCredentials($this->code()))->reason);
        self::assertSame(5, $this->second->left('alice', 'user'));
    }

    #[Test]
    public function anAnswerMeantForAnotherStepIsNotTaken(): void
    {
        $store = new MemoryPendingAuthStore();
        $store->put(new PendingAuth(new UserIdentity('alice'), new RequirementSet([new Requirement('email')]), 0, [], null, ['password'], began: (float) $this->clock->at));
        $pending = new MemoryPendingAuthStore();
        $engine = $this->engine($store);

        self::assertSame('unexpected_factor', $engine->attempt(new TotpCredentials($this->code()))->reason, 'the engine does not hand it over');
        self::assertNotNull($store->get(), 'the waiting sign-in is kept and no try is counted');
        self::assertSame(0, $store->get()->tries);
        self::assertSame('nothing_pending', new TotpStage($store, $this->second)(new TotpCredentials($this->code()))->reason, 'nor would the stage read it');
        self::assertSame('nothing_pending', new BackupCodeStage($pending, $this->second)(new BackupCodeCredentials($this->codes[0]))->reason);
        self::assertSame('invalid_credentials_type', new TotpStage($store, $this->second)(new EmailCredentials('token'))->reason);
        self::assertSame(5, $this->second->left('alice', 'user'));
    }

    #[Test]
    public function signingEveryDeviceOutEndsASignInThatWaitsAndItsAnswerIsNotRead(): void
    {
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine($store);
        $engine->attempt(new PasswordCredentials('alice', 'pw'));
        $this->clock->pass(5);

        $this->devices->signOutAll('alice', 'user', null, null, 'password_changed');

        self::assertSame('pending_cut_off', $engine->attempt(new BackupCodeCredentials($this->codes[0]))->reason);
        self::assertNull($store->get());
        self::assertSame(10, $this->second->state('alice', 'user')->codes, 'the backup code was not spent');
        self::assertSame(5, $this->second->left('alice', 'user'));

        $this->clock->pass(1);
        $engine->attempt(new PasswordCredentials('alice', 'pw'));

        self::assertTrue($engine->attempt(new BackupCodeCredentials($this->codes[0]))->isAuthenticated(), 'a sign-in begun after it goes on as ever');
    }

    #[Test]
    public function turningTheSecondStepOffEndsASignInThatWaitedForIt(): void
    {
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine($store);
        $engine->attempt(new PasswordCredentials('alice', 'pw'));

        $this->second->removeApp('alice', 'user');

        self::assertSame('pending_cut_off', $engine->attempt(new TotpCredentials($this->code()))->reason);
    }

    #[Test]
    public function aGoodTwoStepSignInLeavesTheSignInThrottleWhereItStarted(): void
    {
        $context = new IdentityContext();
        $context->setRequest(new WebRequestDetails(ip: '198.51.100.7'));
        $limiter = new RateLimiter(new MemoryLimitStore(fn(): int => $this->clock->at), new RateLimitConfig());
        $throttle = new SignInThrottle($limiter, $context, new IamConfig(throttleAccountAttempts: 2, throttleAddressAttempts: 3), null);

        for ($signIn = 1; $signIn <= 6; $signIn++) {
            $engine = $this->engine(new MemoryPendingAuthStore(), $throttle);

            self::assertTrue($engine->attempt(new PasswordCredentials('alice', 'pw'))->isPending(), "sign-in {$signIn}");
            self::assertTrue($engine->attempt(new TotpCredentials($this->code()))->isAuthenticated(), "sign-in {$signIn}");

            $this->clock->pass(30);
        }
    }

    private function engine(PendingAuthStoreInterface $store, LoginThrottleInterface $throttle = new NullThrottle()): AuthenticationEngine
    {
        $second = $this->second;
        $policy = new class ($second) implements AuthenticationPolicyInterface {
            public function __construct(private SecondStep $second) {}

            public function requirementsFor(AuthenticationContext $context): RequirementSet
            {
                $answered = array_intersect([SecondStep::APP, SecondStep::BACKUP], $context->completedFactors) !== [];

                return $answered || !$this->second->on((string) $context->identity->id(), $context->identity->type())
                    ? RequirementSet::none()
                    : new RequirementSet([Requirement::anyOf(SecondStep::APP, SecondStep::BACKUP)]);
            }
        };

        return new AuthenticationEngine(
            [
                new FakeStage('password', PasswordCredentials::class, static fn(): AuthenticationResult => AuthenticationResult::authenticated(new UserIdentity('alice'))),
                new TotpStage($store, $second),
                new BackupCodeStage($store, $second),
                new FakeStage('email', EmailCredentials::class, static fn(): AuthenticationResult => AuthenticationResult::authenticated(new UserIdentity('alice'))),
            ],
            $policy,
            $store,
            $this->clock,
            300,
            $throttle,
            5,
            $this->cutoff,
        );
    }

    private function code(): string
    {
        return new OtpFactory()->totp(AppSecret::fromBase32($this->secret))->at($this->clock->at);
    }
}
