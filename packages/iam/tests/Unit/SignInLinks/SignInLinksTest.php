<?php

declare(strict_types=1);

/**
 * Signing in with an account at an identity provider: the subject alone says who it is, and
 * an address links nothing until its holder says so.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\SignInLinks;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Authentication\AuthenticationEngine;
use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\Contract\IdentityReconstructorInterface;
use PHPdot\Iam\Authentication\OAuthCredentials;
use PHPdot\Iam\Authentication\PasswordCredentials as WrongCredentials;
use PHPdot\Iam\Authentication\Requirement;
use PHPdot\Iam\Authentication\RequirementSet;
use PHPdot\Iam\Authentication\Stages\OAuthStage;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\SignInLinks\Contract\EmailHolderInterface;
use PHPdot\Iam\SignInLinks\DatabaseSignInLinkStore;
use PHPdot\Iam\SignInLinks\Event\SignInLinkConnected;
use PHPdot\Iam\SignInLinks\SignInLinks;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\RecordingDispatcher;
use PHPdot\Iam\Tests\Support\RecordingTracer;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\Iam\Tests\Unit\Authentication\ArraySession;
use PHPdot\Iam\Tests\Unit\Authentication\CountingThrottle;
use PHPdot\Iam\Tests\Unit\Authentication\FakePolicy;
use PHPdot\Iam\Tests\Unit\Authentication\FakeStage;
use PHPdot\Iam\Tests\Unit\Authentication\MemoryPendingAuthStore;
use PHPdot\Iam\Tests\Unit\Authentication\OtpCredentials;
use PHPdot\Session\Session;
use PHPdot\Session\SessionId;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

final class SignInLinksTest extends TestCase
{
    private DatabaseSignInLinkStore $store;

    private TickingClock $clock;

    private RecordingDispatcher $events;

    private RecordingTracer $tracer;

    private CountingThrottle $throttle;

    private FakePolicy $policy;

    private MemoryPendingAuthStore $waiting;

    private SignInLinks $links;

    /**
     * @var array<string, string>
     */
    private array $holders = ['ada@example.com' => 'ada', 'eve@example.com' => 'eve'];

    /**
     * @var list<string>
     */
    private array $notAdmitted = [];

    protected function setUp(): void
    {
        $config = new IamConfig();
        $connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        new IamTables($connection, $config)->create();

        $this->store = new DatabaseSignInLinkStore($connection, $config);
        $this->clock = new TickingClock();
        $this->events = new RecordingDispatcher();
        $this->tracer = new RecordingTracer();
        $this->throttle = new CountingThrottle();
        $this->throttle->closed = true;
        $this->policy = new FakePolicy();
        $this->policy->next = RequirementSet::none();
        $this->browser();
    }

    #[Test]
    public function aKnownSubjectSignsInWhateverElseTheProviderNowSays(): void
    {
        $this->store->attach('ada', 'user', 'acme', 'subject-1', 'ada@example.com', 'Ada Example', null, $this->clock->at);
        $this->clock->pass(60);

        $entered = $this->engine()->attempt(new OAuthCredentials('acme', 'subject-1'), ['provider' => 'acme']);

        self::assertTrue($entered->isAuthenticated(), 'the throttle is closed and is not asked: the provider proved the account');
        self::assertSame(['ada', 'user'], [$entered->identity?->id(), $entered->identity?->type()]);
        self::assertSame($this->clock->at, $this->store->held('ada', 'user')[0]->usedAt);
        self::assertSame('ada@example.com', $this->store->held('ada', 'user')[0]->email, 'what the provider says later changes nothing here');
        self::assertSame([[], []], [$this->throttle->failures, $this->throttle->cleared]);
    }

    #[Test]
    public function withTheSecondStepOnAProviderSignInWaitsForItAndTheCallerStillKnowsTheProvider(): void
    {
        $this->store->attach('ada', 'user', 'acme', 'subject-1', null, '', null, $this->clock->at);
        $this->throttle->closed = false;
        $this->policy->next = new RequirementSet([new Requirement('otp')]);
        $engine = $this->engine();

        $result = $engine->attempt(new OAuthCredentials('acme', 'subject-1'), ['provider' => 'acme']);

        self::assertTrue($result->isPending(), 'not signed in yet');
        $waiting = $this->waiting->get();
        self::assertNotNull($waiting);
        self::assertSame([OAuthStage::FACTOR], $waiting->provenFactors);
        self::assertSame('acme', $waiting->attributes['provider'] ?? null);
        self::assertIsString($waiting->attributes['provider']);

        $via = OAuthStage::FACTOR . ':' . $waiting->attributes['provider'] . '+otp';

        self::assertTrue($engine->attempt(new OtpCredentials('123456'))->isAuthenticated());
        self::assertSame('provider:acme+otp', $via);
    }

    #[Test]
    public function anAccountNobodyOwnsSignsNobodyInAndAnAddressNeverLinksIt(): void
    {
        foreach ([['acme', 'subject-1', 'ada@example.com'], ['globex', 'subject-7', 'ADA@example.com']] as [$provider, $subject, $email]) {
            $this->browser();

            self::assertSame('provider_unknown', $this->engine()->attempt(new OAuthCredentials($provider, $subject))->reason, 'whoever holds the address it carries');
            self::assertTrue($this->links->wait($provider, $subject, $email, 'Ada Example'), 'it waits for the holder of the address');
            self::assertSame($provider, $this->links->waits());
            self::assertNull($this->store->owner($provider, $subject));
        }

        self::assertSame([], $this->store->held('ada', 'user'));

        $this->browser();

        self::assertFalse($this->links->wait('acme', 'subject-2', 'new@example.com'), 'nobody holds the address: the application signs the person up');
        self::assertNull($this->links->waits());
        self::assertSame([false, false, false], [$this->links->wait('', 'subject-2', 'ada@example.com'), $this->links->wait('acme', '', 'ada@example.com'), $this->links->wait('acme', 'subject-2', '')]);

        $this->store->attach('eve', 'user', 'acme', 'subject-3', null, '', null, $this->clock->at);

        self::assertFalse($this->links->wait('acme', 'subject-3', 'ada@example.com'), 'an account that has its owner is offered to nobody');
        self::assertSame('provider_unknown', $this->engine()->attempt(new OAuthCredentials('', 'subject-3'))->reason);
        self::assertSame('provider_unknown', $this->engine()->attempt(new OAuthCredentials('acme', ''))->reason);
        self::assertSame('invalid_credentials_type', new OAuthStage($this->store, $this->identities(), $this->clock)(new WrongCredentials('ada', 'pw'))->reason);
    }

    #[Test]
    public function theHolderOfTheAddressConnectsTheWaitingAccountAfterSigningInAndOnlyOnTheirWord(): void
    {
        $this->links->wait('acme', 'subject-1', 'ada@example.com', 'Ada Example', 'https://example.com/ada.png');

        self::assertNull($this->links->offer('eve', 'user'), 'somebody else signed in');
        self::assertNull($this->links->waits(), 'and that ends the wait');

        $this->links->wait('acme', 'subject-1', 'ada@example.com', 'Ada Example');
        $this->clock->pass(601);

        self::assertNull($this->links->offer('ada', 'user'), 'it waited ten minutes');

        $this->links->wait('acme', 'subject-1', 'ada@example.com', 'Ada Example', 'https://example.com/ada.png');
        $this->clock->pass(60);

        self::assertNull($this->links->offer('ada', 'admin'), 'the same id of another kind is somebody else');

        $this->links->wait('acme', 'subject-1', 'ada@example.com', 'Ada Example', 'https://example.com/ada.png');

        self::assertSame(['provider' => 'acme', 'email' => 'ada@example.com', 'name' => 'Ada Example'], $this->links->offer('ada', 'user'));
        self::assertNull($this->store->owner('acme', 'subject-1'), 'being offered connects nothing');
        self::assertTrue($this->links->connect('ada', 'user'));
        self::assertSame(['id' => 'ada', 'type' => 'user'], $this->store->owner('acme', 'subject-1'));
        self::assertSame('https://example.com/ada.png', $this->store->held('ada', 'user')[0]->avatar);

        $told = $this->events->events[count($this->events->events) - 1] ?? null;

        self::assertInstanceOf(SignInLinkConnected::class, $told);
        self::assertSame(['ada', 'user', 'acme', 'subject-1'], [$told->identityId, $told->identityType, $told->provider, $told->subject]);
        self::assertFalse($this->links->connect('ada', 'user'), 'once');

        $this->browser();

        self::assertSame('ada', $this->engine()->attempt(new OAuthCredentials('acme', 'subject-1'))->identity?->id(), 'and from now on the account signs them in');
    }

    #[Test]
    public function aWaitingAccountSomebodyConnectedMeanwhileOrDeclinedOrWhoseAddressChangedHandsIsNotConnected(): void
    {
        $this->links->wait('acme', 'subject-1', 'ada@example.com');
        $this->store->attach('eve', 'user', 'acme', 'subject-1', null, '', null, $this->clock->at);

        self::assertFalse($this->links->connect('ada', 'user'));
        self::assertSame(['id' => 'eve', 'type' => 'user'], $this->store->owner('acme', 'subject-1'));

        $this->links->wait('globex', 'subject-7', 'ada@example.com');
        $this->links->decline();

        self::assertNull($this->links->offer('ada', 'user'));
        self::assertFalse($this->links->connect('ada', 'user'));

        $this->links->wait('globex', 'subject-7', 'ada@example.com');
        $this->holders['ada@example.com'] = 'eve';

        self::assertFalse($this->links->connect('ada', 'user'), 'the address is no longer theirs');
        self::assertSame([], $this->store->held('ada', 'user'));
        self::assertCount(1, $this->store->held('eve', 'user'));

        $this->events->fails = true;
        $this->links->wait('globex', 'subject-7', 'eve@example.com');

        try {
            $this->links->connect('eve', 'user');
            self::fail('an event that could not be recorded was swallowed');
        } catch (RuntimeException) {
            self::assertNotContains('signin_link.event_failed', array_column($this->tracer->logs, 'message'));
        }
    }

    #[Test]
    public function theWaitingAccountOutlivesTheSessionRenewalOfTheSignInThatFollows(): void
    {
        $session = new Session(SessionId::generate(), $this->clock->at, $this->clock->at);
        $links = new SignInLinks($this->store, $this->holderWith(static fn(string $email): array => ['type' => 'user', 'id' => 'ada']), $session, new IamConfig(), null, clock: $this->clock);

        self::assertTrue($links->wait('acme', 'subject-1', 'ada@example.com', 'Ada Example'));

        $before = $session->id();
        $session->regenerate();
        $session->regenerateToken();

        self::assertNotSame($before, $session->id());
        self::assertSame('acme', $links->offer('ada', 'user')['provider'] ?? null, 'however the application orders what it answers about the holder');
        self::assertTrue($links->connect('ada', 'user'));
    }

    #[Test]
    public function aProviderArrivalWhileASignInWaitsIsNotItsAnswerAndCostsItNothing(): void
    {
        $this->store->attach('ada', 'user', 'acme', 'subject-1', null, '', null, $this->clock->at);
        $this->throttle->closed = false;
        $this->policy->next = new RequirementSet([new Requirement('otp')]);
        $engine = $this->engine();
        $engine->attempt(new OAuthCredentials('acme', 'subject-1'));
        $tries = $this->waiting->get()?->tries;

        $again = $engine->attempt(new OAuthCredentials('acme', 'subject-1'));

        self::assertSame('unexpected_factor', $again->reason, 'a waiting sign-in takes only its own step');
        self::assertSame($tries, $this->waiting->get()?->tries);

        $this->waiting->clear();

        self::assertTrue($engine->attempt(new OAuthCredentials('acme', 'subject-1'))->isPending(), 'dropped first, the arrival starts over');
    }

    #[Test]
    public function aPersonNoLongerAdmittedIsRefusedAndTheLinkIsNotStamped(): void
    {
        $this->store->attach('ada', 'user', 'acme', 'subject-1', null, '', null, $this->clock->at);
        $this->notAdmitted = ['ada'];

        $refused = $this->engine()->attempt(new OAuthCredentials('acme', 'subject-1'));

        self::assertSame('provider_refused', $refused->reason, 'told apart from an account nobody owns, which the application may sign up');
        self::assertNull($refused->identity);
        self::assertNull($this->store->held('ada', 'user')[0]->usedAt);
    }

    /**
     * A fresh browser: its own session, and so its own waiting account and waiting sign-in.
     */
    private function browser(): void
    {
        $holders = &$this->holders;
        $this->waiting = new MemoryPendingAuthStore();
        $this->links = new SignInLinks(
            $this->store,
            new class ($holders) implements EmailHolderInterface {
                /**
                 * @param array<string, string> $holders
                 */
                public function __construct(private array &$holders) {}

                public function holder(string $email): array|null
                {
                    $id = $this->holders[strtolower($email)] ?? null;

                    return $id === null ? null : ['id' => $id, 'type' => 'user'];
                }
            },
            new ArraySession(),
            new IamConfig(),
            new ArrayContainer([TracerInterface::class => $this->tracer, EventDispatcherInterface::class => $this->events]),
            clock: $this->clock,
        );
    }

    /**
     * @param \Closure(string): (array{id: string, type: string}|null) $answer
     */
    private function holderWith(\Closure $answer): EmailHolderInterface
    {
        return new class ($answer) implements EmailHolderInterface {
            /**
             * @param \Closure(string): (array{id: string, type: string}|null) $answer
             */
            public function __construct(private \Closure $answer) {}

            public function holder(string $email): array|null
            {
                return ($this->answer)($email);
            }
        };
    }

    private function identities(): IdentityReconstructorInterface
    {
        $notAdmitted = &$this->notAdmitted;

        return new class ($notAdmitted) implements IdentityReconstructorInterface {
            /**
             * @param list<string> $notAdmitted
             */
            public function __construct(private array &$notAdmitted) {}

            public function reconstruct(int|string|null $id, string $type): null|IdentityInterface
            {
                return is_string($id) && $type === 'user' && !in_array($id, $this->notAdmitted, true) ? new UserIdentity($id) : null;
            }
        };
    }

    private function engine(): AuthenticationEngine
    {
        return new AuthenticationEngine(
            [
                new OAuthStage($this->store, $this->identities(), $this->clock),
                new FakeStage('otp', OtpCredentials::class, static fn(): AuthenticationResult => AuthenticationResult::authenticated(new UserIdentity('ada'))),
            ],
            $this->policy,
            $this->waiting,
            $this->clock,
            300,
            $this->throttle,
        );
    }
}
