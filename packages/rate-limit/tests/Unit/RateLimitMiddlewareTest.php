<?php

declare(strict_types=1);

/**
 * The per-client ceiling on configured paths.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Tests\Unit;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPdot\Contracts\Routing\CurrentRouteNameInterface;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\Exception\RateLimitException;
use PHPdot\RateLimit\Exception\TooManyRequests;
use PHPdot\RateLimit\Http\RateLimitMiddleware;
use PHPdot\RateLimit\RateLimiter;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RateLimitMiddlewareTest extends TestCase
{
    private MemoryLimitStore $store;

    private RateLimitMiddleware $middleware;

    protected function setUp(): void
    {
        $config = new RateLimitConfig(paths: [
            '/signin/passkey' => ['most' => 30, 'seconds' => 60],
            '/oauth/' => ['most' => 3, 'seconds' => 60],
            '/oauth/slow' => ['most' => 1, 'seconds' => 600],
            '/me/username-check' => ['most' => 60, 'seconds' => 60],
        ]);
        $this->store = new MemoryLimitStore();
        $this->middleware = new RateLimitMiddleware(new RateLimiter($this->store, $config), $config);
    }

    #[Test]
    public function aPathTakesItsShareFromOneClientThenRefuses(): void
    {
        $answers = [];

        for ($i = 0; $i < 4; $i++) {
            $answers[] = $this->ask('198.51.100.9', '/oauth/google');
        }

        self::assertSame([200, 200, 200, 429], $answers);
        self::assertSame(429, $this->ask('198.51.100.9', '/oauth//google'), 'doubled slashes are the same path');
        self::assertSame(429, $this->ask('198.51.100.9', '/oauth/other'), 'everything under the prefix shares the limit');
        self::assertSame(200, $this->ask('198.51.100.10', '/oauth/google'), 'another client is untouched');
        self::assertSame(200, $this->ask('198.51.100.9', '/signin'), 'a path that is not limited is untouched');
    }

    #[Test]
    public function aRefusalSaysWhenToTryAgainAndIsAnsweredAs429(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->ask('198.51.100.9', '/oauth/google');
        }

        try {
            $this->handle('198.51.100.9', '/oauth/google');
            self::fail('the fourth request was let through');
        } catch (TooManyRequests $refused) {
            self::assertSame(429, $refused->getStatusCode());
            self::assertSame('too_many_requests', $refused->getErrorCode());
            self::assertGreaterThan(50, $refused->retryAfter);
            self::assertLessThanOrEqual(60, $refused->retryAfter);
            self::assertSame(['Retry-After' => (string) $refused->retryAfter], $refused->getHeaders());
            self::assertStringNotContainsString('198.51.100.9', $refused->getMessage());
        }
    }

    #[Test]
    public function theLongestPrefixIsThePathsLimit(): void
    {
        self::assertSame(200, $this->ask('198.51.100.9', '/oauth/slow'));
        self::assertSame(429, $this->ask('198.51.100.9', '/oauth/slow/again'));
        self::assertSame(200, $this->ask('198.51.100.9', '/oauth/google'), 'the shorter prefix keeps its own count');
    }

    #[Test]
    public function aPrefixCoversItselfAndWhatLiesUnderItNeverALookAlike(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->ask('198.51.100.9', '/oauth');
        }

        self::assertSame(429, $this->ask('198.51.100.9', '/oauth/'));
        self::assertSame(200, $this->ask('198.51.100.9', '/oauthx'));
        self::assertSame(200, $this->ask('198.51.100.9', '/signin/passkeys'));
    }

    #[Test]
    public function oneIpv6BlockIsOneClient(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->ask('2001:db8:5:6::' . ($i + 1), '/oauth/google');
        }

        self::assertSame(429, $this->ask('2001:db8:5:6:aaaa::9', '/oauth/google'));
        self::assertSame(200, $this->ask('2001:db8:5:7::1', '/oauth/google'));
    }

    #[Test]
    public function noAddressIsKeptInTheStore(): void
    {
        $this->ask('198.51.100.9', '/oauth/google');

        self::assertSame(1, $this->store->used('rate:path:/oauth/:' . hash('sha256', '198.51.100.9')));
    }

    #[Test]
    public function theAddressTheRequestResolvedIsUsedBeforeThePeers(): void
    {
        $resolved = new ResolvingRequest(new ServerRequest('GET', '/oauth/google', [], null, '1.1', ['REMOTE_ADDR' => '10.0.0.1']));

        for ($i = 0; $i < 3; $i++) {
            $this->middleware->process($resolved, $this->ok());
        }

        self::assertSame(200, $this->ask('10.0.0.1', '/oauth/google'), 'the proxy itself was not counted');
        self::assertSame(429, $this->ask('203.0.113.7', '/oauth/google'));
    }

    #[Test]
    public function aNamedRouteTakesItsOwnLimitBeforeAnyPath(): void
    {
        $config = new RateLimitConfig(
            paths: ['/oauth/' => ['most' => 3, 'seconds' => 60]],
            routes: ['account.username_check' => ['most' => 1, 'seconds' => 60]],
        );
        $named = new RateLimitMiddleware(new RateLimiter($this->store, $config), $config, self::route('account.username_check'));
        $request = new ServerRequest('POST', '/oauth/check', [], null, '1.1', ['REMOTE_ADDR' => '198.51.100.9']);

        self::assertSame(200, $named->process($request, $this->ok())->getStatusCode());
        $this->expectException(TooManyRequests::class);
        $named->process($request, $this->ok());
    }

    #[Test]
    public function aRouteWithNoLimitOfItsOwnFallsBackToItsPath(): void
    {
        $config = new RateLimitConfig(
            paths: ['/oauth/' => ['most' => 1, 'seconds' => 60]],
            routes: ['account.username_check' => ['most' => 5, 'seconds' => 60]],
        );
        $other = new RateLimitMiddleware(new RateLimiter($this->store, $config), $config, self::route('auth.oauth.start'));
        $request = new ServerRequest('GET', '/oauth/google', [], null, '1.1', ['REMOTE_ADDR' => '198.51.100.9']);

        $other->process($request, $this->ok());

        self::assertSame(1, $this->store->used('rate:path:/oauth/:' . hash('sha256', '198.51.100.9')));
        $this->expectException(TooManyRequests::class);
        $other->process($request, $this->ok());
    }

    #[Test]
    public function aRouteLimitWithNoNameStopsTheBoot(): void
    {
        $this->expectException(RateLimitException::class);
        new RateLimitConfig(routes: ['' => ['most' => 1, 'seconds' => 60]]);
    }

    private static function route(string|null $name): CurrentRouteNameInterface
    {
        return new readonly class ($name) implements CurrentRouteNameInterface {
            public function __construct(private string|null $named) {}

            public function name(): string|null
            {
                return $this->named;
            }
        };
    }

    private function ask(string $ip, string $path): int
    {
        try {
            return $this->handle($ip, $path)->getStatusCode();
        } catch (TooManyRequests $refused) {
            return $refused->getStatusCode();
        }
    }

    private function handle(string $ip, string $path): ResponseInterface
    {
        return $this->middleware->process(new ServerRequest('GET', $path, [], null, '1.1', ['REMOTE_ADDR' => $ip]), $this->ok());
    }

    private function ok(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
    }
}
