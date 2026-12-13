<?php

declare(strict_types=1);

/**
 * A remembered browser is signed back in, its cookie replaced on every use, and a copied cookie signs its device out.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Http;

use Closure;
use DateTimeInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Database\TransactionInterface;
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Key;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Iam\Authentication\CacheSignInCutoff;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DatabaseKnownDeviceStore;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Devices\DeviceCookie;
use PHPdot\Iam\Devices\DeviceScope;
use PHPdot\Iam\Devices\SignedInDevices;
use PHPdot\Iam\Http\RememberMeMiddleware;
use PHPdot\Iam\Remember\DatabaseRememberTokenStore;
use PHPdot\Iam\Remember\Event\RememberTokenReused;
use PHPdot\Iam\Remember\RememberMe;
use PHPdot\Iam\Sessions\DatabaseSessionRegistry;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\FakeRememberedSignIn;
use PHPdot\Iam\Tests\Support\IamTables;
use PHPdot\Iam\Tests\Support\RecordingDispatcher;
use PHPdot\Iam\Tests\Support\RecordingTracer;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\Routing\Router;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class RememberMeMiddlewareTest extends TestCase
{
    private const string HERE = '01a1d13d-3514-4cba-b6d9-bacef2bba0b2';

    private const string REMEMBERED = '11111111-1111-4111-8111-111111111111';

    private TickingClock $clock;

    private DatabaseSessionRegistry $sessions;

    private RememberMe $remember;

    private FakeRememberedSignIn $signIn;

    private DeviceScope $scope;

    private Crypto $signer;

    private RecordingTracer $tracer;

    private RecordingDispatcher $events;

    private RememberMeMiddleware $middleware;

    private DatabaseConnection $connection;

    /** @var array<string, object> */
    private array $services = [];

    private SignedInDevices $devices;

    private int $handled = 0;

    protected function setUp(): void
    {
        $config = new IamConfig(signOutRoute: 'auth.signout');
        $connection = $this->connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        new IamTables($connection, $config)->create();

        $router = new Router(new ArrayContainer([]), new ResponseFactory());
        $router->setBaseUrl('https://app.test');
        $router->get('/signin', static fn(): ResponseInterface => new Response())->name('auth.signin');
        $router->post('/signout', static fn(): ResponseInterface => new Response())->name('auth.signout');

        $this->clock = new TickingClock();
        $this->sessions = new DatabaseSessionRegistry($connection, $config, clock: $this->clock);
        $tokens = new DatabaseRememberTokenStore($connection, $config);
        $this->remember = new RememberMe($tokens, $this->sessions, $config, clock: $this->clock);
        $this->signIn = new FakeRememberedSignIn($this->sessions);
        $this->scope = new DeviceScope();
        $this->scope->set(new Device(self::HERE, '198.51.100.7', 'A browser', 'Amman', 'JO'));
        $this->signer = new Crypto(new CryptoConfig(key: Key::generate()));
        $this->tracer = new RecordingTracer();
        $this->events = new RecordingDispatcher();
        $this->devices = new SignedInDevices($this->sessions, $tokens, new DatabaseKnownDeviceStore($connection, $config), new CacheSignInCutoff(new ArrayCache(fn(): int => $this->clock->at), new IamConfig(), clock: $this->clock), clock: $this->clock);
        $this->services = [Router::class => $router, TracerInterface::class => $this->tracer, EventDispatcherInterface::class => $this->events];
        $this->middleware = $this->middleware($config, $this->services);
    }

    /**
     * @param array<string, object> $services
     */
    private function middleware(IamConfig $config, array $services): RememberMeMiddleware
    {
        return new RememberMeMiddleware($this->signIn, $this->remember, $this->devices, $this->scope, $this->signer, new Psr17Factory(), $config, new ArrayContainer($services), clock: $this->clock);
    }

    /**
     * The same middleware in a wired application: one container binding gives the stores
     * their connection and gives the middleware its transaction.
     */
    private function inOneUnit(): void
    {
        $connection = $this->connection;
        $container = new ContainerBuilder()
            ->addDefinitions([
                ...$this->services,
                DatabaseConnection::class => $connection,
                TransactionInterface::class => static fn(ContainerInterface $container): mixed => $container->get(DatabaseConnection::class),
            ])
            ->build();

        self::assertSame($container->get(DatabaseConnection::class), $container->get(TransactionInterface::class));

        $config = new IamConfig(signOutRoute: 'auth.signout');
        $stores = $container->get(DatabaseConnection::class);
        self::assertInstanceOf(DatabaseConnection::class, $stores);
        $this->sessions = new DatabaseSessionRegistry($stores, $config, clock: $this->clock);
        $tokens = new DatabaseRememberTokenStore($stores, $config);
        $this->remember = new RememberMe($tokens, $this->sessions, $config, clock: $this->clock);
        $this->devices = new SignedInDevices($this->sessions, $tokens, new DatabaseKnownDeviceStore($stores, $config), new CacheSignInCutoff(new ArrayCache(fn(): int => $this->clock->at), new IamConfig(), clock: $this->clock), clock: $this->clock);
        $this->middleware = new RememberMeMiddleware($this->signIn, $this->remember, $this->devices, $this->scope, $this->signer, new Psr17Factory(), $config, $container, clock: $this->clock);
    }

    #[Test]
    public function aBrowserWithoutTheCookieGoesThroughUntouched(): void
    {
        $response = $this->send();

        self::assertSame([204, [], 1, []], [$response->getStatusCode(), $response->getHeader('Set-Cookie'), $this->handled, $this->signIn->asked]);
    }

    #[Test]
    public function aRememberedBrowserWhoseSessionEndedIsSignedBackInAndGivenAFreshCookie(): void
    {
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $response = $this->send($cookie);
        $set = $response->getHeader('Set-Cookie');

        self::assertSame(['ada', 'user', self::REMEMBERED], [$this->signIn->asked[0]->identityId, $this->signIn->asked[0]->identityType, $this->signIn->asked[0]->deviceId]);
        self::assertSame([self::REMEMBERED, '198.51.100.7', 'A browser', 'Amman', 'JO'], [$this->scope->current()?->id, $this->scope->current()?->ip, $this->scope->current()?->agent, $this->scope->current()?->city, $this->scope->current()?->country], 'the request acts as the remembered device from here on');
        self::assertCount(2, $set);
        self::assertSame(DeviceCookie::header($this->signer, new IamConfig(), self::REMEMBERED), $set[1], 'the browser is given the device id its remembering belongs to');
        self::assertMatchesRegularExpression('/^__Host-remember=[0-9a-f]{32}\.[A-Za-z0-9_-]{43}; Max-Age=2592000; Path=\/; Secure; HttpOnly; SameSite=Lax$/D', $set[0]);

        $fresh = substr(explode(';', $set[0])[0], strlen('__Host-remember='));

        self::assertNotSame($cookie, $fresh);
        self::assertNotNull($this->remember->proved($fresh));
        self::assertSame($this->sessions->find((string) $this->signIn->current)?->endsAt, $this->clock->at + 30 * 86400);
        self::assertSame([], $this->tracer->logs);
    }

    #[Test]
    public function aSecondTabArrivingWithTheSameCookieIsLetInAndKeepsTheCookieTheFirstWasGiven(): void
    {
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $this->send($cookie);
        $this->signIn->current = null;
        $this->clock->pass(5);

        $response = $this->send($cookie);

        self::assertCount(2, $this->signIn->asked);
        self::assertNotNull($this->signIn->current);
        self::assertSame([], $response->getHeader('Set-Cookie'), 'a second fresh cookie would strand the first');
    }

    #[Test]
    public function aCookieThatComesBackLongAfterItWasSpentSignsItsDeviceOutAndRaisesTheAlarm(): void
    {
        $standing = $this->sessions->open('ada', 'user', new Device(self::REMEMBERED), 'token-1', 'password', 86400);
        $elsewhere = $this->sessions->open('ada', 'user', new Device(self::HERE), 'token-2', 'password', 86400);
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $this->remember->redeem($cookie);
        $next = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $this->clock->pass(61);

        $response = $this->send($cookie);

        self::assertSame([], $this->signIn->asked, 'a copy signs nobody in');
        self::assertSame(['__Host-remember=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax'], $response->getHeader('Set-Cookie'));
        self::assertNull($this->sessions->stands($standing, 'ada', 'user'));
        self::assertSame('remember_token_reused', $this->sessions->find($standing)?->revokedReason);
        self::assertNotNull($this->sessions->stands($elsewhere, 'ada', 'user'), 'the person\'s other devices are left alone');
        self::assertNull($this->remember->proved($next), 'the rightful cookie dies with the copy: nobody can tell which is which');
        $this->assertAlarm();
        self::assertSame([['warning', 'remember.token_reused'], ['notice', 'remember.refused']], array_map(static fn(array $log): array => [$log['level'], $log['message']], $this->tracer->logs));
        self::assertSame('cookie_copied', $this->tracer->logs[1]['context']['reason'] ?? null);
        self::assertSame(self::HERE, $this->scope->current()?->id);

        $this->send($cookie);

        self::assertCount(1, $this->events->events, 'the alarm is raised once');
    }

    #[Test]
    public function anAlarmThatCannotBeRecordedFailsTheRequest(): void
    {
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $this->remember->redeem($cookie);
        $this->clock->pass(61);
        $this->events->fails = true;

        try {
            $this->send($cookie);
            self::fail('a copied cookie was met and the alarm was lost without a word');
        } catch (RuntimeException) {
            self::assertNotContains('remember.event_failed', array_column($this->tracer->logs, 'message'));
        }
    }

    #[Test]
    public function withATransactionAnAlarmThatCannotBeRecordedLeavesTheDeviceSignedIn(): void
    {
        $this->inOneUnit();
        $standing = $this->sessions->open('ada', 'user', new Device(self::REMEMBERED), 'token-1', 'password', 86400);
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $this->remember->redeem($cookie);
        $this->clock->pass(61);
        $this->events->fails = true;

        try {
            $this->send($cookie);
            self::fail('the alarm was lost without a word');
        } catch (RuntimeException) {
            self::assertNotNull($this->sessions->stands($standing, 'ada', 'user'), 'the sign-out went back with the alarm');
            self::assertNull($this->sessions->find($standing)?->revokedReason);
            self::assertContains('remember.token_reused', array_column($this->tracer->logs, 'message'), 'a copy that was met is always written down, whatever becomes of the alarm');
        }

        $this->events->fails = false;
        $this->send($cookie);

        self::assertSame('remember_token_reused', $this->sessions->find($standing)?->revokedReason, 'the next time the cookie comes, the device is signed out');
        $this->assertAlarm();
    }

    #[Test]
    public function withoutATransactionTheSignOutStandsEvenWhenTheAlarmIsLost(): void
    {
        $standing = $this->sessions->open('ada', 'user', new Device(self::REMEMBERED), 'token-1', 'password', 86400);
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $this->remember->redeem($cookie);
        $this->clock->pass(61);
        $this->events->fails = true;

        try {
            $this->send($cookie);
            self::fail('the alarm was lost without a word');
        } catch (RuntimeException) {
            self::assertSame('remember_token_reused', $this->sessions->find($standing)?->revokedReason);
        }
    }

    #[Test]
    public function aCookieThatStandsForNobodyIsTakenAway(): void
    {
        $response = $this->send(str_repeat('0', 32) . '.' . str_repeat('A', 43));

        self::assertSame([[], 1], [$this->signIn->asked, $this->handled]);
        self::assertSame(['__Host-remember=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax'], $response->getHeader('Set-Cookie'));
        self::assertSame(['cookie_not_alive', null], [$this->tracer->logs[0]['context']['reason'] ?? null, $this->tracer->logs[0]['context']['identity_id'] ?? null]);
        self::assertSame(self::HERE, $this->scope->current()?->id);
    }

    #[Test]
    public function aRememberedPersonWhoIsNoLongerAdmittedLosesTheRememberingOfTheDevice(): void
    {
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $spare = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $this->signIn->admits = false;

        $response = $this->send($cookie);

        self::assertCount(1, $this->signIn->asked);
        self::assertSame(['__Host-remember=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax'], $response->getHeader('Set-Cookie'));
        self::assertNull($this->remember->proved($spare));
        self::assertSame(['person_not_admitted', 'ada'], [$this->tracer->logs[0]['context']['reason'] ?? null, $this->tracer->logs[0]['context']['identity_id'] ?? null]);
    }

    #[Test]
    public function aSignedInBrowserKeepsItsCookieUntilTheRequestAsksForAFreshOne(): void
    {
        $session = $this->sessions->open('ada', 'user', new Device(self::HERE), 'token-1', 'password', 3600);
        $cookie = (string) $this->remember->issue('ada', 'user', self::HERE, $session);
        $this->signIn->current = $session;

        $response = $this->send($cookie);

        self::assertSame([[], [], $session], [$response->getHeader('Set-Cookie'), $this->signIn->asked, $this->scope->session()]);
        self::assertNotNull($this->remember->proved($cookie), 'a signed-in request spends nothing');

        $this->scope->renew();
        $set = $this->send($cookie)->getHeader('Set-Cookie');

        self::assertCount(1, $set);
        self::assertMatchesRegularExpression('/^__Host-remember=[0-9a-f]{32}\.[A-Za-z0-9_-]{43}; /', $set[0]);
        self::assertStringNotContainsString($cookie, $set[0]);

        self::assertSame(['__Host-remember=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax'], $this->send('not-a-cookie')->getHeader('Set-Cookie'), 'a cookie that proves nothing is not renewed');

        $this->sessions->end($session, 'signed_out');

        self::assertSame(['__Host-remember=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax'], $this->send($cookie)->getHeader('Set-Cookie'), 'nor is one renewed under a session that ended');
        self::assertSame([], $this->send()->getHeader('Set-Cookie'), 'and a browser without the cookie is not given one');
    }

    #[Test]
    public function aBrowserThatSignsTheOthersOutIsGivenAFreshCookieInPlaceOfTheOneItHeld(): void
    {
        foreach (['its own token revoked with the rest' => false, 'its own token spared' => true] as $what => $spared) {
            $session = $this->sessions->open('ada', 'user', new Device(self::HERE), 'token-' . $what, 'password', 3600);
            $cookie = (string) $this->remember->issue('ada', 'user', self::HERE, $session);
            $elsewhere = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
            $this->signIn->current = $session;

            $set = $this->send($cookie, during: function () use ($session, $cookie, $spared): void {
                $this->devices->signOutAll('ada', 'user', $session, $spared ? explode('.', $cookie)[0] : null, 'signed_out_by_person');
                $this->scope->renew();
            })->getHeader('Set-Cookie');

            self::assertCount(1, $set, $what);
            self::assertMatchesRegularExpression('/^__Host-remember=[0-9a-f]{32}\.[A-Za-z0-9_-]{43}; /', $set[0], $what);

            $fresh = substr(explode(';', $set[0])[0], strlen('__Host-remember='));

            self::assertNotNull($this->remember->proved($fresh), $what);
            self::assertNull($this->remember->proved($cookie), $what . ': the cookie it replaces is dead');
            self::assertNull($this->remember->proved($elsewhere), $what);
        }
    }

    #[Test]
    public function aRememberedSignInKeepsTheEndOfTheSignInItRenews(): void
    {
        $first = $this->sessions->open('ada', 'user', new Device(self::REMEMBERED), 'token-1', 'password', 600, endsAt: $this->clock->at + 86400);
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED, $first);
        $ends = $this->clock->at + 86400;
        $this->clock->pass(3600);

        $set = $this->send($cookie)->getHeader('Set-Cookie');
        $entered = (string) $this->signIn->current;

        self::assertSame($ends, $this->signIn->asked[0]->expiresAt);
        self::assertSame($ends, $this->sessions->find($entered)?->endsAt, 'however often it is remembered, a sign-in lasts thirty days at most');
        self::assertSame($entered, $this->scope->session(), 'the rest of the request acts under the new session');

        $fresh = substr(explode(';', $set[0])[0], strlen('__Host-remember='));
        $this->clock->at = $ends - 1;

        self::assertNotNull($this->remember->proved($fresh));

        $this->clock->pass(1);

        self::assertNull($this->remember->proved($fresh), 'and the cookie it renews never outlives it');
    }

    #[Test]
    public function aSignOutPostedAfterTheSessionEndedIsNotSignedBackInFirst(): void
    {
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $spare = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);

        $response = $this->send($cookie, 'POST', '/signout', ['Sec-Fetch-Site' => 'same-origin']);

        self::assertSame([303, 'https://app.test/signin', 0, []], [$response->getStatusCode(), $response->getHeaderLine('Location'), $this->handled, $this->signIn->asked]);
        self::assertSame(['__Host-remember=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax'], $response->getHeader('Set-Cookie'));
        self::assertNull($this->remember->proved($cookie));
        self::assertNull($this->remember->proved($spare));
        self::assertSame('signout.remembered_device_ended', $this->tracer->logs[0]['message']);
    }

    #[Test]
    public function aSignOutPostedFromAnotherSiteEndsNothing(): void
    {
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $spare = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);

        $response = $this->send($cookie, 'POST', '/signout', ['Sec-Fetch-Site' => 'cross-site']);

        self::assertSame([204, 1], [$response->getStatusCode(), $this->handled]);
        self::assertCount(1, $this->signIn->asked, 'it is treated as any other request; the application\'s own checks judge it');
        self::assertNotNull($this->remember->proved($spare));

        $other = (string) $this->remember->issue('bob', 'user', self::REMEMBERED);
        $this->signIn->current = null;

        self::assertSame(204, $this->send($other, 'GET', '/signout')->getStatusCode(), 'only a POST signs out');
    }

    #[Test]
    public function aCookieTheApplicationSetItselfIsLeftAsItIs(): void
    {
        $cookie = (string) $this->remember->issue('ada', 'user', self::REMEMBERED);
        $response = $this->send($cookie, own: '__Host-remember=; Max-Age=0; Path=/');

        self::assertSame(['__Host-remember=; Max-Age=0; Path=/'], $response->getHeader('Set-Cookie'));
    }

    /**
     * One alarm, for that device, ready for the queue: its envelope says when, and that a guest brought the cookie.
     */
    private function assertAlarm(): void
    {
        self::assertCount(1, $this->events->events);
        $alarm = $this->events->events[0];
        self::assertInstanceOf(RememberTokenReused::class, $alarm);
        self::assertInstanceOf(AsyncEventInterface::class, $alarm);
        self::assertSame(['ada', 'user', self::REMEMBERED], [$alarm->identityId, $alarm->identityType, $alarm->deviceId]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $alarm->envelope->event_id);
        self::assertSame($this->clock->now()->format(DateTimeInterface::ATOM), $alarm->envelope->occurred_at);
        self::assertSame(['guest', null, $this->tracer->context()->toTraceparent()], [$alarm->envelope->actor_id, $alarm->envelope->workspace_id, $alarm->envelope->traceparent]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(string|null $cookie = null, string $method = 'GET', string $path = '/mail', array $headers = [], string|null $own = null, Closure|null $during = null): ResponseInterface
    {
        $request = new ServerRequest($method, 'https://app.test' . $path, $headers)->withCookieParams($cookie === null ? [] : ['__Host-remember' => $cookie]);
        $handled = &$this->handled;

        return $this->middleware->process($request, new class ($handled, $own, $during) implements RequestHandlerInterface {
            public function __construct(
                private int &$handled,
                private readonly string|null $own,
                private readonly Closure|null $during,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->handled++;

                if ($this->during !== null) {
                    ($this->during)();
                }

                return $this->own === null ? new Response(204) : new Response(204, ['Set-Cookie' => $this->own]);
            }
        });
    }
}
