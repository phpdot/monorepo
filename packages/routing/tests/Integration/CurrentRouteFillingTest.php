<?php

declare(strict_types=1);

/**
 * The router fills the request's CurrentRoute on a match, with an address built from configuration,
 * and leaves it empty when nothing matched.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Tests\Integration;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\Response;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Routing\CurrentRoute;
use PHPdot\Routing\Route\RouteScope;
use PHPdot\Routing\Router;
use PHPdot\Routing\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class CurrentRouteFillingTest extends TestCase
{
    private CurrentRoute $current;

    private Router $router;

    protected function setUp(): void
    {
        $container = new StubContainer();
        $this->current = new CurrentRoute();
        $container->set(CurrentRoute::class, $this->current);
        $this->router = new Router($container, new ResponseFactory());
        $this->router->get('/mail/{id:int}', static fn(): ResponseInterface => new Response())->name('mail.open');
    }

    #[Test]
    public function aMatchFillsItBeforeTheHandlerRuns(): void
    {
        $seen = null;
        $this->router->get('/now', function () use (&$seen): ResponseInterface {
            $seen = $this->current->name();

            return new Response();
        })->name('now');

        $this->router->handle(new ServerRequest('GET', '/now'));

        self::assertSame('now', $seen);
    }

    #[Test]
    public function itCarriesTheParametersAndTheQuery(): void
    {
        $this->router->handle(new ServerRequest('GET', '/mail/5?tab=all&page=2'));

        self::assertSame('mail.open', $this->current->name());
        self::assertSame(['id' => 5], $this->current->params());
        self::assertSame('/mail/5?tab=all&page=2', $this->current->url());
        self::assertTrue($this->current->is('mail'));
    }

    #[Test]
    public function theAddressIsOnTheConfiguredHostNeverTheRequests(): void
    {
        $this->router->setBaseUrl('https://net5.example');

        $this->router->handle(new ServerRequest('GET', 'http://evil.example:8080/mail/5?tab=all#frag', ['Host' => 'evil.example:8080']));

        self::assertSame('https://net5.example/mail/5?tab=all', $this->current->url());
    }

    #[Test]
    public function withoutAConfiguredHostTheAddressIsAPathEvenWhenTheRequestNamesAHost(): void
    {
        $this->router->handle(new ServerRequest('GET', 'https://user:secret@evil.example/mail/5', ['Host' => 'evil.example']));

        self::assertSame('/mail/5', $this->current->url());
    }

    #[Test]
    public function aScopedRouteIsAddressedOnItsScopesHost(): void
    {
        $this->router->setBaseUrl('https://net5.example');
        $this->router->get('/inbox', static fn(): ResponseInterface => new Response())->name('apps:inbox')
            ->scope(new RouteScope('apps')->host('apps.net5.example:9700'));

        $this->router->handle(new ServerRequest('GET', '/inbox', ['Host' => 'apps.net5.example:9700']));

        self::assertSame('https://apps.net5.example:9700/inbox', $this->current->url());
    }

    #[Test]
    public function theBasePathStaysInTheAddress(): void
    {
        $this->router->setBaseUrl('https://net5.example');
        $this->router->setBasePath('/app');

        $this->router->handle(new ServerRequest('GET', '/app/mail/5?tab=all'));

        self::assertSame('https://net5.example/app/mail/5?tab=all', $this->current->url());
    }

    #[Test]
    public function nothingMatchedLeavesItEmpty(): void
    {
        $missing = $this->router->handle(new ServerRequest('GET', '/nowhere'));
        $refused = $this->router->handle(new ServerRequest('DELETE', '/mail/5'));

        self::assertSame([404, 405], [$missing->getStatusCode(), $refused->getStatusCode()]);
        self::assertNull($this->current->name());
        self::assertSame('', $this->current->url());
        self::assertFalse($this->current->is('mail'));
    }

    #[Test]
    public function aContainerWithoutOneIsNotAsked(): void
    {
        $container = new class implements ContainerInterface {
            public function get(string $id): never
            {
                throw new RuntimeException("Nothing here: {$id}");
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
        $router = new Router($container, new ResponseFactory());
        $router->get('/plain', static fn(): ResponseInterface => new Response(204));

        self::assertSame(204, $router->handle(new ServerRequest('GET', '/plain'))->getStatusCode());
    }
}
