<?php

declare(strict_types=1);

/**
 * A password from a browser not seen before waits for the code the person is sent: the
 * paths from the right password to signed in, or to starting over.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\SignInCode;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Key;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Authentication\AuthenticationContext;
use PHPdot\Iam\Authentication\AuthenticationEngine;
use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\Contract\AuthenticationPolicyInterface;
use PHPdot\Iam\Authentication\NullThrottle;
use PHPdot\Iam\Authentication\PasswordCredentials;
use PHPdot\Iam\Authentication\Requirement;
use PHPdot\Iam\Authentication\RequirementSet;
use PHPdot\Iam\Authentication\SignInCodeCredentials;
use PHPdot\Iam\Authentication\Stages\EmailCodeStage;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DatabaseKnownDeviceStore;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Devices\KnownDevices;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\SignInCode\DatabaseSignInCodeStore;
use PHPdot\Iam\SignInCode\SignInCodes;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\RecordingTracer;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\Iam\Tests\Unit\Authentication\FakeStage;
use PHPdot\Iam\Tests\Unit\Authentication\MemoryPendingAuthStore;
use PHPdot\Iam\Tests\Unit\Authentication\OtpCredentials;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\RateLimiter;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SignInCodesTest extends TestCase
{
    private const string BROWSER = '01a1d13d-3514-4cba-b6d9-bacef2bba0b2';

    private const string OWNER = '7a2e4c1b-9d3f-4b8a-8e6c-5f1a2b3c4d5e';

    private DatabaseConnection $connection;

    private TickingClock $clock;

    private KnownDevices $known;

    private RecordingTracer $tracer;

    private SignInCodes $codes;

    private RecordingCodeDelivery $delivery;

    private bool $secondStepOn = false;

    private DeviceScope $device;

    private Crypto $signer;

    private RateLimiter $limiter;

    protected function setUp(): void
    {
        $config = new IamConfig();
        $this->connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        new IamTables($this->connection, $config)->create();

        $this->clock = new TickingClock();
        $this->device = new DeviceScope();
        $this->device->set(new Device(self::BROWSER));
        $this->known = new KnownDevices(new DatabaseKnownDeviceStore($this->connection, $config), $config, clock: $this->clock);
        $this->tracer = new RecordingTracer();
        $this->delivery = new RecordingCodeDelivery();
        $this->signer = new Crypto(new CryptoConfig(key: Key::generate()));
        $this->limiter = new RateLimiter(new MemoryLimitStore(fn(): int => $this->clock->at), new RateLimitConfig());

        /**
         * Sends are not spaced here: these tests are about answering. The sends' own limits have tests of their own.
         */
        $this->codes = $this->codes(new IamConfig(signInCodeResendSeconds: 0, signInCodeDailySends: 1000));
    }

    #[Test]
    public function aPasswordFromANewBrowserWaitsForTheMailedCodeAndTheBrowserIsKnownAfter(): void
    {
        $store = new MemoryPendingAuthStore();
        $engine = $this->engine($store);

        $result = $engine->attempt(new PasswordCredentials('ada@example.com', 'pw'), $this->here());

        self::assertTrue($result->isPending(), 'not signed in yet');
        self::assertSame(['device'], $result->pendingAuth()?->current()->factors());
        self::assertTrue($this->codes->send($result->pendingAuth()));
        self::assertCount(1, $this->delivery->mailed);
        self::assertSame(['ada', 'user', 600], [$this->delivery->mailed[0]['id'], $this->delivery->mailed[0]['type'], $this->delivery->mailed[0]['seconds']]);

        $right = $this->right();

        self::assertMatchesRegularExpression('/^[0-9]{6}$/D', $right);
        self::assertSame(0, $this->rows("id LIKE '%{$right}%' OR marker_hash LIKE '%{$right}%'"), 'the code is kept nowhere');
        self::assertStringNotContainsString($right, json_encode([$this->tracer->logs, $this->delivery->mailed], JSON_THROW_ON_ERROR));

        self::assertSame('code_wrong', $engine->attempt(new SignInCodeCredentials($right === '111111' ? '222222' : '111111'))->reason);
        self::assertSame('unexpected_factor', $engine->attempt(new OtpCredentials($right))->reason, 'another step\'s page cannot answer for it');

        $entered = $engine->attempt(new SignInCodeCredentials(substr($right, 0, 3) . ' ' . substr($right, 3)));

        self::assertTrue($entered->isAuthenticated(), 'however it is typed');
        self::assertSame('ada', $entered->identity?->id());
        self::assertNull($store->get());
        self::assertSame('nothing_pending', $engine->attempt(new SignInCodeCredentials($right))->reason, 'a code works once');

        $this->known->remember('ada', 'user', self::BROWSER);

        self::assertTrue($this->engine(new MemoryPendingAuthStore())->attempt(new PasswordCredentials('ada@example.com', 'pw'), $this->here())->isAuthenticated(), 'a known browser signs in with the password alone');
    }

    #[Test]
    public function wrongCodesForTheAccountCloseTheStepAcrossFreshSignIns(): void
    {
        $first = $this->waiting();

        for ($try = 0; $try < 3; $try++) {
            self::assertSame('code_wrong', $first['engine']->attempt(new SignInCodeCredentials($this->wrong()))->reason);
        }

        self::assertSame(2, $this->codes->left('ada', 'user'));

        $fresh = $this->waiting();

        for ($try = 0; $try < 2; $try++) {
            self::assertSame('code_wrong', $fresh['engine']->attempt(new SignInCodeCredentials($this->wrong()))->reason);
        }

        self::assertSame('code_expired', $fresh['engine']->attempt(new SignInCodeCredentials($this->right()))->reason, 'five wrong for the account, whichever code, and even the right one waits');
        self::assertSame(0, $this->codes->left('ada', 'user'));

        $this->clock->pass(600);
        $later = $this->waiting();

        self::assertTrue($later['engine']->attempt(new SignInCodeCredentials($this->right()))->isAuthenticated(), 'the window ran out');
    }

    #[Test]
    public function aCodeFinishesOnlyItsOwnSignInAndARightAnswerGivesBackItsAttempt(): void
    {
        $mine = $this->waiting();
        $this->clock->pass(1);
        $theirs = $this->waiting();
        $theirCode = $this->right();

        self::assertSame('code_wrong', $mine['engine']->attempt(new SignInCodeCredentials($theirCode))->reason, 'a code mailed for another sign-in does not finish this one');
        self::assertSame(4, $this->codes->left('ada', 'user'), 'it is read against this sign-in\'s own code, and counted');
        self::assertNotNull($theirs['store']->get());

        $this->clock->pass(1);
        $third = $this->waiting();
        $third['engine']->attempt(new SignInCodeCredentials($this->wrong()));

        self::assertTrue($third['engine']->attempt(new SignInCodeCredentials($this->right()))->isAuthenticated());
        self::assertSame(3, $this->codes->left('ada', 'user'), 'the right try is taken back; the wrong ones stay counted');
        self::assertTrue($theirs['engine']->attempt(new SignInCodeCredentials($theirCode))->isAuthenticated(), 'a sign-in elsewhere never ends their code');
    }

    #[Test]
    public function startingOverInTheSameBrowserNeedsTheWaitingSignInDroppedFirstAndMailsAFreshCode(): void
    {
        $waiting = $this->waiting();
        $earlier = $this->right();

        self::assertSame('unexpected_factor', $waiting['engine']->attempt(new PasswordCredentials('ada@example.com', 'pw'), $this->here())->reason, 'a waiting sign-in takes only its own step');

        $this->clock->pass(5);
        $waiting['store']->clear();
        $again = $waiting['engine']->attempt(new PasswordCredentials('ada@example.com', 'pw'), $this->here())->pendingAuth();

        self::assertNotNull($again);
        self::assertTrue($this->codes->send($again));
        self::assertSame('code_wrong', $waiting['engine']->attempt(new SignInCodeCredentials($earlier))->reason, 'the earlier code ended with the earlier sign-in');
        self::assertTrue($waiting['engine']->attempt(new SignInCodeCredentials($this->right()))->isAuthenticated());
    }

    #[Test]
    public function aCodeThatWasNotDeliveredIsDroppedAndTheEarlierOneStaysGood(): void
    {
        $waiting = $this->waiting();
        $delivered = $this->right();
        $pending = $waiting['store']->get();
        self::assertNotNull($pending);

        $this->delivery->holds = true;

        self::assertFalse($this->codes->send($pending), 'the application would not write again so soon');
        self::assertCount(1, $this->delivery->mailed);

        $this->delivery->holds = false;
        $this->delivery->breaks = true;

        self::assertFalse($this->codes->send($pending), 'a failing delivery is not an error for the person');
        self::assertContains('signin.code_delivery_failed', array_column($this->tracer->logs, 'message'));
        self::assertSame(1, $this->rows('consumed_at IS NULL AND superseded_at IS NULL'), 'only the delivered one lives');
        self::assertTrue($waiting['engine']->attempt(new SignInCodeCredentials($delivered))->isAuthenticated());
    }

    #[Test]
    public function sendingAgainEndsTheEarlierCode(): void
    {
        $waiting = $this->waiting();
        $earlier = $this->right();
        $pending = $waiting['store']->get();
        self::assertNotNull($pending);

        $this->clock->pass(30);

        self::assertTrue($this->codes->send($pending));
        self::assertCount(2, $this->delivery->mailed);
        self::assertNotSame($earlier, $this->right());
        self::assertSame('code_wrong', $waiting['engine']->attempt(new SignInCodeCredentials($earlier))->reason);
        self::assertTrue($waiting['engine']->attempt(new SignInCodeCredentials($this->right()))->isAuthenticated());
    }

    #[Test]
    public function aCodeIsSentAgainOnlyFiveMinutesAfterTheLastAndThreeTimesADayOnOneDevice(): void
    {
        $this->codes = $this->codes(new IamConfig());
        $waiting = $this->waiting();
        $pending = $waiting['store']->get();
        self::assertNotNull($pending);

        self::assertFalse($this->codes->send($pending), 'the code sent at sign-in counts');
        self::assertSame(300, $this->codes->wait('ada', 'user'));

        $this->clock->pass(120);
        self::assertFalse($this->codes->send($pending));
        self::assertSame(180, $this->codes->wait('ada', 'user'), 'a held send never makes the wait longer');
        self::assertContains('send_held', array_column(array_column($this->tracer->logs, 'context'), 'reason'));

        $this->clock->pass(180);
        self::assertSame(0, $this->codes->wait('ada', 'user'));
        self::assertTrue($this->codes->send($pending));

        $this->clock->pass(300);
        self::assertTrue($this->codes->send($pending));
        self::assertCount(3, $this->delivery->mailed);

        $this->clock->pass(300);
        self::assertFalse($this->codes->send($pending), 'three a day');
        self::assertSame(86400 - 900, $this->codes->wait('ada', 'user'));

        $this->clock->pass(86400 - 900);
        self::assertTrue($this->codes->send($pending), 'a new day');
    }

    #[Test]
    public function codesSpentFromOneDeviceNeverHoldBackOrEndTheOwnersOnTheirs(): void
    {
        $this->codes = $this->codes(new IamConfig());
        $stranger = $this->waiting();
        $pending = $stranger['store']->get();
        self::assertNotNull($pending);

        $this->clock->pass(300);
        self::assertTrue($this->codes->send($pending));

        $this->device->set(new Device(self::OWNER));
        $owner = $this->waiting();
        $code = $this->right();

        $this->device->set(new Device(self::BROWSER));
        $this->clock->pass(300);
        self::assertTrue($this->codes->send($pending), 'the stranger sends again while the owner\'s code waits');

        $this->clock->pass(1);
        self::assertFalse($this->codes->send($pending), 'whoever has the password spent the day on their own device');

        $this->device->set(new Device(self::OWNER));
        self::assertSame(0, $this->codes->wait('ada', 'user'), 'the owner\'s device has sends of its own');
        self::assertTrue($owner['engine']->attempt(new SignInCodeCredentials($code))->isAuthenticated(), "the stranger's sends never ended the owner's code");
    }

    #[Test]
    public function wrongAnswersFromOneDeviceNeverCloseTheOwnersOnTheirs(): void
    {
        $stranger = $this->waiting();

        for ($try = 0; $try < 5; $try++) {
            $stranger['engine']->attempt(new SignInCodeCredentials($this->wrong()));
        }

        self::assertSame(0, $this->codes->left('ada', 'user'), 'closed on the stranger\'s device');

        $this->device->set(new Device(self::OWNER));
        $owner = $this->waiting();

        self::assertSame(5, $this->codes->left('ada', 'user'), "the owner's device has answers of its own");
        self::assertTrue($owner['engine']->attempt(new SignInCodeCredentials($this->right()))->isAuthenticated());
    }

    #[Test]
    public function aSignInIsSentCodesAndAnsweredOnlyOnTheDeviceItBeganOn(): void
    {
        $this->codes = $this->codes(new IamConfig());
        $waiting = $this->waiting();
        $code = $this->right();
        $pending = $waiting['store']->get();
        self::assertNotNull($pending);

        $this->clock->pass(300);
        $this->device->set(new Device('5f0c6a8e-2b44-4c1e-9a7d-3e2f1b0c9d8a'));

        self::assertFalse($this->codes->isOnItsDevice($pending));
        self::assertFalse($this->codes->send($pending), 'a browser that dropped its device cookie is no new device with sends of its own');
        self::assertNull($this->codes->answer($pending, $code));
        self::assertContains('other_device', array_column(array_column($this->tracer->logs, 'context'), 'reason'));
        self::assertCount(1, $this->delivery->mailed);

        $this->device->set(new Device(self::BROWSER));
        self::assertTrue($this->codes->isOnItsDevice($pending));
        self::assertTrue($waiting['engine']->attempt(new SignInCodeCredentials($code))->isAuthenticated());
    }

    #[Test]
    public function aSignInThatNamesNoDeviceIsSentNoCode(): void
    {
        $pending = $this->engine(new MemoryPendingAuthStore())->attempt(new PasswordCredentials('ada@example.com', 'pw'))->pendingAuth();

        self::assertNotNull($pending);
        self::assertFalse($this->codes->send($pending));
        self::assertSame([], $this->delivery->mailed);
    }

    #[Test]
    public function aSendTheDeliveryRefusesTakesNoTurn(): void
    {
        $this->codes = $this->codes(new IamConfig());
        $waiting = $this->waiting();
        $pending = $waiting['store']->get();
        self::assertNotNull($pending);

        $this->clock->pass(300);
        $this->delivery->holds = true;
        self::assertFalse($this->codes->send($pending));

        $this->delivery->holds = false;
        self::assertSame(0, $this->codes->wait('ada', 'user'));
        self::assertTrue($this->codes->send($pending));
    }

    #[Test]
    public function theDeliveryIsGivenAnIdAndTheCodeIsRevealedOnlyWhileItCanBeUsed(): void
    {
        $this->waiting();
        $first = $this->delivery->mailed[0]['code'];

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $first, 'the id of the row, not the code');
        self::assertMatchesRegularExpression('/^[0-9]{6}$/D', $this->codes->reveal('ada', 'user', $first)?->reveal() ?? '');
        self::assertNull($this->codes->reveal('bob', 'user', $first), 'not their code');
        self::assertNull($this->codes->reveal('ada', 'client', $first));
        self::assertNull($this->codes->reveal('ada', 'user', str_repeat('0', 32)), 'a code nobody asked for');

        $this->clock->pass(30);
        $this->waiting();

        self::assertNotNull($this->codes->reveal('ada', 'user', $first), 'another sign-in leaves it: it ends only with its own');

        $this->clock->pass(600);

        self::assertNull($this->codes->reveal('ada', 'user', $this->delivery->mailed[1]['code']), 'it ran out');
    }

    #[Test]
    public function aCodeIsRevealedWhileALaterOneIsBeingHeldBack(): void
    {
        $waiting = $this->waiting();
        $pending = $waiting['store']->get();
        self::assertNotNull($pending);
        $during = null;
        $this->clock->pass(1);
        $this->delivery->holds = true;
        $this->delivery->asked = function () use (&$during): void {
            $during = $this->codes->reveal('ada', 'user', $this->delivery->mailed[0]['code']);
        };

        self::assertFalse($this->codes->send($pending));
        self::assertNotNull($during, 'a worker writing the first message at that moment still has its code');
    }

    #[Test]
    public function aCodeRunsOutAndADayAllowsOnlySoManyAnswers(): void
    {
        $waiting = $this->waiting(new MemoryPendingAuthStore(), 100_000);
        $right = $this->right();
        $this->clock->pass(600);

        self::assertSame('code_expired', $waiting['engine']->attempt(new SignInCodeCredentials($right))->reason, 'ten minutes');

        for ($window = 0; $window < 4; $window++) {
            $again = $this->waiting();

            for ($try = 0; $try < 5; $try++) {
                self::assertSame('code_wrong', $again['engine']->attempt(new SignInCodeCredentials($this->wrong()))->reason);
            }

            $this->clock->pass(600);
        }

        $last = $this->waiting();

        self::assertSame('code_expired', $last['engine']->attempt(new SignInCodeCredentials($this->right()))->reason, 'twenty answers in a day, and even the right one waits');
    }

    #[Test]
    public function withTheSecondStepOnItIsAskedInsteadOfAMailedCodeAndWithNothingWaitingNothingIsRead(): void
    {
        $this->secondStepOn = true;
        $store = new MemoryPendingAuthStore();
        $result = $this->engine($store)->attempt(new PasswordCredentials('ada@example.com', 'pw'), $this->here());

        self::assertSame(['otp'], $result->pendingAuth()?->current()->factors());
        self::assertSame('unexpected_factor', $this->engine($store)->attempt(new SignInCodeCredentials('123456'))->reason);
        self::assertSame('nothing_pending', new EmailCodeStage($store, $this->codes)(new SignInCodeCredentials('123456'))->reason);
        self::assertSame('nothing_pending', $this->engine(new MemoryPendingAuthStore())->attempt(new SignInCodeCredentials('123456'))->reason);
        self::assertSame('invalid_credentials_type', new EmailCodeStage($store, $this->codes)(new OtpCredentials('123456'))->reason);
        self::assertSame(5, $this->codes->left('ada', 'user'));
        self::assertSame([], $this->delivery->mailed);
    }

    /**
     * @return array{engine: AuthenticationEngine, store: MemoryPendingAuthStore} A browser whose sign-in waits for the code just mailed
     */
    private function waiting(MemoryPendingAuthStore $store = new MemoryPendingAuthStore(), int $pendingTtl = 600): array
    {
        $engine = $this->engine($store, $pendingTtl);
        $pending = $engine->attempt(new PasswordCredentials('ada@example.com', 'pw'), $this->here())->pendingAuth();

        self::assertNotNull($pending);
        self::assertTrue($this->codes->send($pending));

        return ['engine' => $engine, 'store' => $store];
    }

    private function codes(IamConfig $config): SignInCodes
    {
        return new SignInCodes(
            new DatabaseSignInCodeStore($this->connection, $config),
            $this->delivery,
            $this->signer,
            $this->limiter,
            $config,
            $this->device,
            new ArrayContainer([TracerInterface::class => $this->tracer]),
            clock: $this->clock,
        );
    }

    /**
     * @return array<string, string> The request's device, as the application gives it with the password
     */
    private function here(): array
    {
        return [SignInCodes::DEVICE => (string) $this->device->current()?->id];
    }

    private function right(): string
    {
        return $this->codes->reveal('ada', 'user', $this->delivery->mailed[count($this->delivery->mailed) - 1]['code'])?->reveal()
            ?? self::fail('the code just mailed can no longer be used');
    }

    private function wrong(): string
    {
        return $this->right() === '111111' ? '222222' : '111111';
    }

    private function engine(MemoryPendingAuthStore $store, int $pendingTtl = 600): AuthenticationEngine
    {
        $known = $this->known;
        $secondStepOn = $this->secondStepOn;
        $policy = new class ($known, $secondStepOn) implements AuthenticationPolicyInterface {
            public function __construct(private KnownDevices $known, private bool $secondStepOn) {}

            public function requirementsFor(AuthenticationContext $context): RequirementSet
            {
                if ($context->completedFactors !== ['password']) {
                    return RequirementSet::none();
                }

                if ($this->secondStepOn) {
                    return new RequirementSet([new Requirement('otp')]);
                }

                return $this->known->knows((string) $context->identity->id(), $context->identity->type(), '01a1d13d-3514-4cba-b6d9-bacef2bba0b2')
                    ? RequirementSet::none()
                    : new RequirementSet([new Requirement(SignInCodes::FACTOR)]);
            }
        };

        return new AuthenticationEngine(
            [
                new FakeStage('password', PasswordCredentials::class, static fn(): AuthenticationResult => AuthenticationResult::authenticated(new UserIdentity('ada'))),
                new EmailCodeStage($store, $this->codes),
                new FakeStage('otp', OtpCredentials::class, static fn(): AuthenticationResult => AuthenticationResult::authenticated(new UserIdentity('ada'))),
            ],
            $policy,
            $store,
            $this->clock,
            $pendingTtl,
            new NullThrottle(),
            5,
        );
    }

    private function rows(string $where): int
    {
        $found = $this->connection->selectOne("SELECT count(*) AS n FROM iam_signin_codes WHERE {$where}")['n'] ?? 0;

        return is_numeric($found) ? (int) $found : 0;
    }
}
