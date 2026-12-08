<?php

declare(strict_types=1);

/**
 * A generated link is a full URL whenever the router knows the host: the route's own, or the default base URL.
 * The host never comes from a request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Tests\Integration;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\Response;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Route\RouteScope;
use PHPdot\Routing\Router;
use PHPdot\Routing\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class AbsoluteUrlTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router(new StubContainer(), new ResponseFactory());
    }

    #[Test]
    public function withoutAnyHostTheLinkIsAPathAsBefore(): void
    {
        $this->router->get('/mail/{id}', static fn(): ResponseInterface => new Response())->name('mail.open');

        self::assertSame('/mail/5', $this->router->url('mail.open', ['id' => 5]));
    }

    #[Test]
    public function theDefaultBaseUrlMakesEveryLinkAbsolute(): void
    {
        $this->router->setBaseUrl('https://net5.example');
        $this->router->get('/', static fn(): ResponseInterface => new Response())->name('home');
        $this->router->get('/mail/{id}', static fn(): ResponseInterface => new Response())->name('mail.open');

        self::assertSame('https://net5.example/', $this->router->url('home'));
        self::assertSame('https://net5.example/mail/5', $this->router->url('mail.open', ['id' => 5]));
        self::assertSame('https://net5.example/mail/5?page=2', $this->router->url('mail.open', ['id' => 5], ['page' => 2]));
    }

    #[Test]
    public function aScopedRouteIsLinkedOnItsScopesHost(): void
    {
        $this->router->setBaseUrl('https://net5.example');
        $this->router->addScope(new RouteScope('apps')->host('apps.net5.example:9700'));
        $this->router->get('/inbox', static fn(): ResponseInterface => new Response())->name('inbox')->scope($this->router->getScope('apps'));
        $this->router->get('/about', static fn(): ResponseInterface => new Response())->name('about');

        self::assertSame('https://apps.net5.example:9700/inbox', $this->router->url('inbox'));
        self::assertSame('https://net5.example/about', $this->router->url('about'));
    }

    #[Test]
    public function aScopedRouteIsAbsoluteEvenWithoutADefaultBaseUrl(): void
    {
        $this->router->get('/inbox', static fn(): ResponseInterface => new Response())->name('inbox')->scope(new RouteScope('apps')->host('apps.net5.example'));

        self::assertSame('https://apps.net5.example/inbox', $this->router->url('inbox'));
    }

    #[Test]
    public function aRouteWithItsOwnHostIsLinkedOnIt(): void
    {
        $this->router->get('/status', static fn(): ResponseInterface => new Response())->name('status')->host('status.net5.example');

        self::assertSame('https://status.net5.example/status', $this->router->url('status'));
    }

    #[Test]
    public function withSeveralHostsTheFirstOneIsLinked(): void
    {
        $this->router->get('/inbox', static fn(): ResponseInterface => new Response())->name('inbox')->hosts(['net5.example', 'www.net5.example']);

        self::assertSame('https://net5.example/inbox', $this->router->url('inbox'));
    }

    #[Test]
    public function theBasePathComesAfterTheHost(): void
    {
        $this->router->setBaseUrl('https://net5.example');
        $this->router->setBasePath('/app');
        $this->router->get('/', static fn(): ResponseInterface => new Response())->name('home');
        $this->router->get('/users', static fn(): ResponseInterface => new Response())->name('users');

        self::assertSame('https://net5.example/app', $this->router->url('home'));
        self::assertSame('https://net5.example/app/users', $this->router->url('users'));
    }

    #[Test]
    public function aPlainHttpBaseUrlIsAcceptedForLocalWork(): void
    {
        $this->router->setBaseUrl('http://localhost:8080/');
        $this->router->get('/users', static fn(): ResponseInterface => new Response())->name('users');

        self::assertSame('http://localhost:8080/users', $this->router->url('users'));
    }

    #[Test]
    public function theHostOfARequestNeverReachesALink(): void
    {
        $seen = '';
        $this->router->setBaseUrl('https://net5.example');
        $this->router->get('/reset', function () use (&$seen): ResponseInterface {
            $seen = $this->router->url('reset');

            return new Response();
        })->name('reset');

        $this->router->handle(new ServerRequest('GET', 'https://evil.example/reset', ['Host' => 'evil.example', 'X-Forwarded-Host' => 'evil.example']));

        self::assertSame('https://net5.example/reset', $seen);
    }

    #[Test]
    public function thePathAloneIsStillAvailable(): void
    {
        $this->router->setBaseUrl('https://net5.example');
        $this->router->get('/mail/{id}', static fn(): ResponseInterface => new Response())->name('mail.open');

        self::assertSame('/mail/5', $this->router->getUrlGenerator()->path('mail.open', ['id' => 5]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notOrigins(): array
    {
        return [
            'no scheme' => ['net5.example'],
            'another scheme' => ['ftp://net5.example'],
            'a path' => ['https://net5.example/app'],
            'a query' => ['https://net5.example?x=1'],
            'credentials' => ['https://user:pass@net5.example'],
            'a space' => ['https://net5 .example'],
            'empty' => [''],
        ];
    }

    #[Test]
    #[DataProvider('notOrigins')]
    public function aBaseUrlThatIsNotAnOriginIsRefused(string $url): void
    {
        $this->expectException(RoutingException::class);

        $this->router->setBaseUrl($url);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notHosts(): array
    {
        return [
            'a scheme' => ['https://net5.example'],
            'a path' => ['net5.example/app'],
            'a space' => ['net5 .example'],
            'credentials' => ['user@net5.example'],
        ];
    }

    #[Test]
    #[DataProvider('notHosts')]
    public function aRouteHostThatIsNotAHostIsRefusedWhenLinked(string $host): void
    {
        $this->router->get('/inbox', static fn(): ResponseInterface => new Response())->name('inbox')->host($host);

        $this->expectException(RoutingException::class);

        $this->router->url('inbox');
    }
}
