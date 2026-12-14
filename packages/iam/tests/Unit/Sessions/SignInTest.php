<?php

declare(strict_types=1);

/**
 * Completing a sign-in, checking it on every request, and signing out.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Sessions;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Authentication\CacheSignInCutoff;
use PHPdot\Iam\Authentication\Contract\IdentityReconstructorInterface;
use PHPdot\Iam\Authentication\Contract\IdentityRevalidatorInterface;
use PHPdot\Iam\Authentication\SessionAuthenticator;
use PHPdot\Iam\Authentication\TrustingRevalidator;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DatabaseKnownDeviceStore;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Devices\KnownDevices;
use PHPdot\Iam\Devices\SignedInDevices;
use PHPdot\Iam\Exception\SessionsNotChecked;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Remember\DatabaseRememberTokenStore;
use PHPdot\Iam\Remember\RememberMe;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Sessions\SignIn;
use PHPdot\Iam\Sessions\StandingRevalidator;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\RecordingTracer;
use PHPdot\Iam\Tests\Support\StandingAccounts;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\Iam\Tests\Unit\Authentication\ArraySession;
use PHPdot\Iam\Tests\Unit\Authentication\MemoryPendingAuthStore;
use PHPdot\Iam\Tests\Unit\Devices\DeviceLabelsTest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SignInTest extends TestCase
{
    private const string BROWSER = '01a1d13d-3514-4cba-b6d9-bacef2bba0b2';

    private TickingClock $clock;

    private ArraySession $session;

    private DatabaseSessionRegistry $registry;

    private RememberMe $remember;

    private KnownDevices $known;

    private DeviceScope $scope;

    private DatabaseKnownDeviceStore $store;

    private SessionAuthenticator $authenticator;

    private RecordingTracer $tracer;

    private SignIn $signIn;

    private IdentityReconstructorInterface $reconstructor;

    private DatabaseRememberTokenStore $tokens;

    private SignedInDevices $devices;

    /**
     * @var list<string>
     */
    private array $refused = [];

    protected function setUp(): void
    {
        $config = new IamConfig();
        $connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        new IamTables($connection, $config)->create();

        $this->clock = new TickingClock();
        $this->session = new ArraySession();
        $this->registry = new DatabaseSessionRegistry($connection, $config, clock: $this->clock);
        $tokens = new DatabaseRememberTokenStore($connection, $config);
        $store = $this->store = new DatabaseKnownDeviceStore($connection, $config);
        $this->remember = new RememberMe($tokens, $this->registry, $config, clock: $this->clock);
        $this->known = new KnownDevices($store, $config, clock: $this->clock);
        $this->scope = new DeviceScope();
        $this->scope->set(new Device(self::BROWSER, '198.51.100.7', DeviceLabelsTest::EDGE_ON_WINDOWS, 'Amman', 'JO'));
        $this->tracer = new RecordingTracer();
        $refused = &$this->refused;
        $reconstructor = new class ($refused) implements IdentityReconstructorInterface {
            /**
             * @param list<string> $refused
             */
            public function __construct(
                private array &$refused,
            ) {}

            public function reconstruct(int|string|null $id, string $type): IdentityInterface|null
            {
                return $type !== 'user' || in_array($id, $this->refused, true) ? null : new UserIdentity((string) $id);
            }
        };
        $this->reconstructor = $reconstructor;
        $this->tokens = $tokens;
        $revalidator = new StandingRevalidator($this->session, $this->registry, $config, new StandingAccounts());
        $this->authenticator = new SessionAuthenticator($this->session, $reconstructor, new MemoryPendingAuthStore(), $revalidator);
        $this->devices = new SignedInDevices($this->registry, $tokens, $store, new CacheSignInCutoff(new ArrayCache(fn(): int => $this->clock->at), new IamConfig(), clock: $this->clock), clock: $this->clock);
        $this->signIn = new SignIn(
            $this->session,
            $this->authenticator,
            $this->registry,
            $this->devices,
            $this->known,
            $this->scope,
            $reconstructor,
            $config,
            $tokens,
            $revalidator,
            new ArrayContainer([TracerInterface::class => $this->tracer]),
            clock: $this->clock,
        );
    }

    #[Test]
    public function aSignInRenewsTheSessionRegistersItAndMakesTheBrowserKnownUnderAFreshId(): void
    {
        $before = $this->session->id();
        $csrf = $this->session->token();

        $registered = (string) $this->signIn->enter(new UserIdentity('ada'), 'password');
        $record = $this->registry->find($registered);
        $device = (string) $this->scope->current()?->id;

        self::assertNotSame($before, $this->session->id(), 'the session a visitor came with is never the signed-in one');
        self::assertTrue($this->session->lastRegenerateDestroyed());
        self::assertNotSame($csrf, $this->session->token());
        self::assertSame(hash('sha256', $this->session->id()), $record?->tokenHash, 'the hash of the new session id, never the id');
        self::assertSame(['ada', 'user', 'password', $this->clock->at + 7200, $this->clock->at + 30 * 86400], [$record->identityId, $record->identityType, $record->signedInWith, $record->expiresAt, $record->endsAt]);
        self::assertSame([$registered, $registered], [$this->signIn->current(), $this->scope->session()]);
        self::assertNotSame(self::BROWSER, $device, 'an id planted in the browser before the sign-in never becomes the trusted one');
        self::assertSame([$device, true], [$record->deviceId, $this->scope->freshened()]);
        self::assertSame([true, false], [$this->known->knows('ada', 'user', $device), $this->known->knows('ada', 'user', self::BROWSER)]);
        self::assertSame('ada', $this->authenticator->current()?->id());
        self::assertSame([['info', 'signin.succeeded', ['identity_id' => 'ada', 'via' => 'password']]], array_map(static fn(array $log): array => [$log['level'], $log['message'], $log['context']], $this->tracer->logs));
        $entry = $this->registry->devices('ada', 'user', $device)[0];

        self::assertSame(['Edge', 'Windows', false], [$entry->browser, $entry->system, $entry->handheld], 'the device is read from what its browser said');
    }

    #[Test]
    public function aKnownBrowserKeepsItsIdAndSigningInAgainEndsTheSessionItReplaces(): void
    {
        $this->known->remember('ada', 'user', self::BROWSER);

        $first = (string) $this->signIn->enter(new UserIdentity('ada'), 'password');

        self::assertSame([self::BROWSER, false], [$this->scope->current()?->id, $this->scope->freshened()]);

        $second = (string) $this->signIn->enter(new UserIdentity('ada'), 'password+totp');

        self::assertSame('replaced', $this->registry->find($first)?->revokedReason);
        self::assertNotNull($this->registry->stands($second, 'ada', 'user'));
        self::assertSame($second, $this->signIn->current());
    }

    #[Test]
    public function twoPeopleInOneBrowserAreNotAskedAtEverySwitch(): void
    {
        $this->known->remember('bob', 'user', self::BROWSER);

        $this->signIn->enter(new UserIdentity('ada'), 'password');
        $fresh = (string) $this->scope->current()?->id;

        self::assertNotSame(self::BROWSER, $fresh);
        self::assertTrue($this->known->knows('bob', 'user', $fresh), 'the other person known in this browser is carried to its new id');

        $this->signIn->enter(new UserIdentity('bob'), 'password');

        self::assertSame($fresh, $this->scope->current()?->id, 'so the browser is not renewed again for them');
    }

    #[Test]
    public function aSignInWhoseProofNoLongerStandsIsUndone(): void
    {
        $this->known->remember('ada', 'user', self::BROWSER);
        $earlier = (string) $this->signIn->enter(new UserIdentity('ada'), 'password');
        $this->scope->set(new Device('11111111-1111-4111-8111-111111111111'));
        $this->tracer->logs = [];

        self::assertNull($this->signIn->enter(new UserIdentity('ada'), 'password', stillStands: static fn(): bool => false));
        self::assertNull($this->authenticator->current());
        self::assertNull($this->signIn->current());
        self::assertSame(['11111111-1111-4111-8111-111111111111', false], [$this->scope->current()?->id, $this->scope->freshened()], 'the browser keeps the id it came with');
        self::assertFalse($this->known->knows('ada', 'user', '11111111-1111-4111-8111-111111111111'));
        self::assertSame([], $this->registry->devices('ada', 'user', self::BROWSER), 'the session it opened is ended, and the one it replaced stays ended: ' . $earlier);
        self::assertSame(['signin.refused', ['reason' => 'ended_meanwhile', 'identity_id' => 'ada']], [$this->tracer->logged()[0]['message'], $this->tracer->logged()[0]['context']]);
        self::assertNotNull($this->signIn->enter(new UserIdentity('ada'), 'password', stillStands: static fn(): bool => true));
    }

    #[Test]
    public function aSessionThatWasEndedFailsTheNextRequestAndActivityIsNotedWhenDue(): void
    {
        $registered = (string) $this->signIn->enter(new UserIdentity('ada'), 'password');

        $this->clock->pass(200);
        self::assertNotNull($this->authenticator->current());
        self::assertSame($this->clock->at - 200, $this->registry->find($registered)?->lastSeenAt, 'not due yet');

        $this->clock->pass(200);
        self::assertNotNull($this->authenticator->current());
        self::assertSame([$this->clock->at, $this->clock->at + 7200], [$this->registry->find($registered)?->lastSeenAt, $this->registry->find($registered)?->expiresAt]);

        $this->registry->end($registered, 'signed_out_by_person');

        self::assertNull($this->authenticator->current(), 'signed out from another device');
        self::assertSame(1, $this->session->invalidations());

        $again = (string) $this->signIn->enter(new UserIdentity('ada'), 'password');
        $this->clock->pass(7200);

        self::assertNull($this->authenticator->current(), 'two hours without activity: ' . $again);

        $this->signIn->enter(new UserIdentity('ada'), 'password');
        $this->session->remove(SignIn::SESSION_KEY);

        self::assertNull($this->authenticator->current(), 'a signed-in session that names no registered session is not believed');
    }

    #[Test]
    public function aRememberedPersonComesBackInUntilTheEndOfTheSignInThatRememberedThem(): void
    {
        $first = (string) $this->signIn->enter(new UserIdentity('ada'), 'password');
        $device = (string) $this->scope->current()?->id;
        $cookie = (string) $this->remember->issue('ada', 'user', $device, $first);
        $ends = $this->clock->at + 30 * 86400;
        $this->clock->pass(30 * 86400 - 600);
        $this->scope->keepDevice();
        $this->scope->set(new Device($device));

        $again = (string) $this->signIn->reenter($this->remember->redeem($cookie) ?? self::fail('the cookie should stand'));

        self::assertSame(['remembered', $ends, $ends], [$this->registry->find($again)?->signedInWith, $this->registry->find($again)?->endsAt, $this->registry->find($again)?->expiresAt], 'however often it is remembered, a sign-in lasts thirty days at most');
        self::assertFalse($this->scope->freshened(), 'a remembered browser is a known one');

        $next = (string) $this->remember->issue('ada', 'user', $device, $again);
        $this->refused[] = 'ada';

        self::assertNull($this->signIn->reenter($this->remember->redeem($next) ?? self::fail('the cookie should stand')), 'a person who may no longer sign in is not let back in');
    }

    #[Test]
    public function aRememberedEntryIsUndoneWhenItsTokenWasRevokedWhileItCameIn(): void
    {
        $first = (string) $this->signIn->enter(new UserIdentity('ada'), 'password');
        $device = (string) $this->scope->current()?->id;
        $cookie = (string) $this->remember->issue('ada', 'user', $device, $first);
        $remembered = $this->remember->redeem($cookie) ?? self::fail('the cookie should stand');

        $this->devices->signOutAll('ada', 'user', null, null, 'password_reset');

        self::assertNull($this->signIn->reenter($remembered), 'every device was signed out between the cookie being read and the session being opened');
        self::assertNull($this->authenticator->current());
        self::assertSame([], $this->registry->devices('ada', 'user', $device));
    }

    #[Test]
    public function aDeviceUnusedForNinetyDaysIsAskedAgainAndEverySignInOnItStampsItUsed(): void
    {
        $this->signIn->enter(new UserIdentity('ada'), 'password');
        $device = (string) $this->scope->current()?->id;

        $this->clock->pass(89 * 86400);
        self::assertTrue($this->known->knows('ada', 'user', $device));

        $this->signIn->leave();
        $this->signIn->enter(new UserIdentity('ada'), 'password');
        self::assertSame($device, $this->scope->current()?->id, 'known still: no fresh id');

        $this->clock->pass(89 * 86400);
        self::assertTrue($this->known->knows('ada', 'user', $device), 'the sign-in on day 89 stamped it used');

        $this->clock->pass(2 * 86400);
        self::assertFalse($this->known->knows('ada', 'user', $device), 'ninety days unused: asked again, though nothing ran');

        $this->signIn->leave();
        $this->signIn->enter(new UserIdentity('ada'), 'password');
        self::assertNotSame($device, $this->scope->current()?->id, 'a device asked again is given a fresh id, as one never seen');
    }

    #[Test]
    public function aRememberedBrowserComingBackStampsItsDeviceUsed(): void
    {
        $registered = (string) $this->signIn->enter(new UserIdentity('ada'), 'password');
        $device = (string) $this->scope->current()?->id;
        $cookie = (string) $this->remember->issue('ada', 'user', $device, $registered);

        $this->clock->pass(29 * 86400);
        $this->scope->keepDevice();
        $this->scope->set(new Device($device));
        self::assertNotNull($this->signIn->reenter($this->remember->redeem($cookie) ?? self::fail('the cookie should stand')));

        $this->clock->pass(89 * 86400);
        self::assertTrue($this->known->knows('ada', 'user', $device));
    }

    #[Test]
    public function aShorterKnownDeviceDaysAsksSooner(): void
    {
        $this->signIn->enter(new UserIdentity('ada'), 'password');
        $device = (string) $this->scope->current()?->id;
        $short = new KnownDevices($this->store, new IamConfig(knownDeviceDays: 7), clock: $this->clock);

        $this->clock->pass(8 * 86400);

        self::assertSame([true, false], [$this->known->knows('ada', 'user', $device), $short->knows('ada', 'user', $device)]);
    }

    #[Test]
    public function signingOutEndsTheSessionAndTheRememberTokenOnThisDeviceAndKeepsItKnown(): void
    {
        $registered = (string) $this->signIn->enter(new UserIdentity('ada'), 'password');
        $device = (string) $this->scope->current()?->id;
        $cookie = (string) $this->remember->issue('ada', 'user', $device, $registered);
        $elsewhere = $this->registry->open('ada', 'user', new Device('11111111-1111-4111-8111-111111111111'), 'token-2', 'password', 7200);
        $sameDevice = $this->registry->open('ada', 'user', new Device($device), 'token-3', 'password', 7200);

        $ended = $this->signIn->leave();
        sort($ended);
        $expected = [$registered, $sameDevice];
        sort($expected);

        self::assertSame($expected, $ended, 'it answers the sessions it ended, so their sockets can close; never another device\'s');

        self::assertSame('signed_out', $this->registry->find($registered)?->revokedReason);
        self::assertNull($this->remember->proved($cookie));
        self::assertTrue($this->known->knows('ada', 'user', $device), 'the next sign-in from here asks for no code');
        self::assertNotNull($this->registry->stands($elsewhere, 'ada', 'user'));
        self::assertSame([null, null, null], [$this->authenticator->current(), $this->signIn->current(), $this->scope->session()]);
        self::assertSame('signout.done', $this->tracer->logs[1]['message']);

        self::assertSame([], $this->signIn->leave());
        self::assertNull($this->signIn->current(), 'signing out twice is harmless');
    }

    #[Test]
    public function noSessionIsRegisteredWhileNothingChecksThatSessionsStillStand(): void
    {
        $unchecked = new SignIn(
            $this->session,
            $this->authenticator,
            $this->registry,
            $this->devices,
            $this->known,
            $this->scope,
            $this->reconstructor,
            new IamConfig(),
            $this->tokens,
            new TrustingRevalidator(),
            null,
            clock: $this->clock,
        );
        $before = $this->session->id();

        try {
            $unchecked->enter(new UserIdentity('ada'), 'password');
            self::fail('a session was registered that nothing would ever check');
        } catch (SessionsNotChecked $refused) {
            self::assertStringContainsString(StandingRevalidator::class, $refused->getMessage());
            self::assertStringContainsString(IdentityRevalidatorInterface::class, $refused->getMessage());
        }

        self::assertSame($before, $this->session->id(), 'nothing happened: no session renewed, none registered');
        self::assertNull($this->authenticator->current());
        self::assertSame([], $this->registry->devices('ada', 'user', self::BROWSER));
        self::assertSame(self::BROWSER, $this->scope->current()?->id);

        $wrapped = new StandingRevalidator($this->session, $this->registry, new IamConfig(), new StandingAccounts());
        $checked = new SignIn($this->session, $this->authenticator, $this->registry, $this->devices, $this->known, $this->scope, $this->reconstructor, new IamConfig(), $this->tokens, $wrapped, null, clock: $this->clock);

        self::assertNotNull($checked->enter(new UserIdentity('ada'), 'password'), 'the session and the account both stand');
    }

    #[Test]
    public function anIdentityWithoutAnIdIsNotSignedIn(): void
    {
        self::assertNull($this->signIn->enter(new UserIdentity(''), 'password'));
        self::assertNull($this->signIn->current());
    }
}
