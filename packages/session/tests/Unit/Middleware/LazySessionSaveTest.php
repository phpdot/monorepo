<?php

declare(strict_types=1);

/**
 * A session born on a request and left empty is neither stored nor sent; one that holds anything is kept.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Unit\Middleware;

use PHPdot\Http\Message\ServerRequest;
use PHPdot\Session\Handler\ArrayHandler;
use PHPdot\Session\Middleware\SessionMiddleware;
use PHPdot\Session\Session;
use PHPdot\Session\SessionConfig;
use PHPdot\Session\SessionManager;
use PHPdot\Session\Tests\Stubs\TouchingRequestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;

final class LazySessionSaveTest extends TestCase
{
    private ArrayHandler $handler;
    private SessionManager $manager;
    private SessionMiddleware $middleware;

    protected function setUp(): void
    {
        $this->handler = new ArrayHandler();
        $this->manager = new SessionManager($this->handler, new SessionConfig(name: 'sid', gcProbability: 0));
        $this->middleware = new SessionMiddleware($this->manager);
    }

    #[Test]
    public function aThousandVisitorsWithoutACookieLeaveNoSessionBehind(): void
    {
        for ($visit = 0; $visit < 1000; $visit++) {
            $response = $this->ask(new TouchingRequestHandler());

            self::assertFalse($response->hasHeader('Set-Cookie'));
        }

        self::assertSame(0, $this->stored());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function statuses(): array
    {
        return ['a page' => [200], 'a redirect' => [302], 'a missing page' => [404], 'a refused form' => [422], 'a failure' => [500]];
    }

    #[Test]
    #[DataProvider('statuses')]
    public function anUntouchedNewSessionIsDroppedWhateverTheStatus(int $status): void
    {
        $response = $this->ask(new TouchingRequestHandler($status));

        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame(0, $this->stored());
    }

    #[Test]
    public function aPageWhoseFormAskedForTheTokenKeepsItsSession(): void
    {
        $response = $this->ask(new TouchingRequestHandler(200, static function (Session $session): void {
            $session->token();
        }));

        self::assertTrue($this->handler->exists($this->cookie($response)));
    }

    #[Test]
    public function anErrorThatKeptSomethingKeepsItsSession(): void
    {
        $response = $this->ask(new TouchingRequestHandler(422, static function (Session $session): void {
            $session->set('typed', 'ada');
        }));

        self::assertTrue($this->handler->exists($this->cookie($response)));
    }

    #[Test]
    public function aFlashedMessageKeepsItsSession(): void
    {
        $response = $this->ask(new TouchingRequestHandler(302, static function (Session $session): void {
            $session->flash('notice', 'saved');
        }));

        self::assertTrue($this->handler->exists($this->cookie($response)));
    }

    #[Test]
    public function aCookieNamingNoStoredSessionLeavesNothingBehind(): void
    {
        $response = $this->ask(new TouchingRequestHandler(), str_repeat('a', 64));

        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame(0, $this->stored());
    }

    #[Test]
    public function aMalformedCookieLeavesNothingBehind(): void
    {
        $response = $this->ask(new TouchingRequestHandler(), 'invalid!');

        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame(0, $this->stored());
    }

    #[Test]
    public function aCookieNamingAnExpiredSessionLeavesNothingBehind(): void
    {
        $manager = new SessionManager($this->handler, new SessionConfig(name: 'sid', lifetime: 1, gcProbability: 0));
        $expired = $manager->start(null);
        $this->handler->write($expired->id(), json_encode([
            'data' => ['user_id' => 42],
            'flash_new' => [],
            'flash_old' => [],
            'token' => 'kept',
            'created_at' => time() - 100,
            'last_activity' => time() - 100,
        ], JSON_THROW_ON_ERROR), 0);

        $response = new SessionMiddleware($manager)->process(
            new ServerRequest('GET', '/')->withCookieParams(['sid' => $expired->id()]),
            new TouchingRequestHandler(),
        );

        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame(0, $this->stored());
    }

    #[Test]
    public function aStoredSessionIsStillSavedAndSentWhenItIsEmpty(): void
    {
        $known = $this->manager->start(null);
        $this->manager->save($known);

        $response = $this->ask(new TouchingRequestHandler(), $known->id());

        self::assertSame($known->id(), $this->cookie($response));
        self::assertSame(1, $this->stored());
    }

    #[Test]
    public function signingOutDestroysTheStoredSessionAndClearsTheCookie(): void
    {
        $known = $this->known();

        $response = $this->ask(new TouchingRequestHandler(200, static function (Session $session): void {
            $session->invalidate();
        }), $known->id());

        self::assertSame(['sid=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax'], $response->getHeader('Set-Cookie'));
        self::assertSame(0, $this->stored());
    }

    #[Test]
    public function signingOutWithAMessageKeepsTheNewSessionAndSendsItsCookie(): void
    {
        $known = $this->known();

        $response = $this->ask(new TouchingRequestHandler(302, static function (Session $session): void {
            $session->invalidate();
            $session->flash('notice', 'signed out');
        }), $known->id());

        self::assertNotSame($known->id(), $this->cookie($response));
        self::assertTrue($this->handler->exists($this->cookie($response)));
        self::assertFalse($this->handler->exists($known->id()));
        self::assertSame(1, $this->stored());
    }

    #[Test]
    public function aDestroyedSessionWithNoCookieToClearSendsNothing(): void
    {
        $response = $this->ask(new TouchingRequestHandler(200, static function (Session $session): void {
            $session->invalidate();
        }));

        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame(0, $this->stored());
    }

    #[Test]
    public function aCookieNamingNothingIsLeftAloneWhenNothingWasDestroyed(): void
    {
        $response = $this->ask(new TouchingRequestHandler(), str_repeat('b', 64));

        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    #[Test]
    public function signingInOnAFreshSessionKeepsIt(): void
    {
        $response = $this->ask(new TouchingRequestHandler(302, static function (Session $session): void {
            $session->regenerate(true);
            $session->set('user_id', 42);
        }));

        self::assertTrue($this->handler->exists($this->cookie($response)));
        self::assertSame(1, $this->stored());
    }

    #[Test]
    public function anEmptySessionSaysSoUntilItHoldsSomething(): void
    {
        $session = $this->manager->start(null);

        self::assertTrue($session->isEmpty());

        $session->token();

        self::assertFalse($session->isEmpty());
    }

    private function known(): Session
    {
        $known = $this->manager->start(null);
        $known->set('user_id', 42);
        $this->manager->save($known);

        return $known;
    }

    private function ask(TouchingRequestHandler $handler, string|null $cookie = null): ResponseInterface
    {
        $request = new ServerRequest('GET', '/');

        return $this->middleware->process(
            $cookie === null ? $request : $request->withCookieParams(['sid' => $cookie]),
            $handler,
        );
    }

    private function cookie(ResponseInterface $response): string
    {
        self::assertSame(1, preg_match('/^sid=([^;]+)/', $response->getHeaderLine('Set-Cookie'), $found));

        return $found[1] ?? '';
    }

    private function stored(): int
    {
        $sessions = new ReflectionProperty(ArrayHandler::class, 'storage')->getValue($this->handler);

        return is_countable($sessions) ? count($sessions) : -1;
    }
}
