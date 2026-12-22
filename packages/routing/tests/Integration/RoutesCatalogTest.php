<?php

declare(strict_types=1);

/**
 * RoutesCatalog serves the exposed routes as a script under a content-hashed address.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Tests\Integration;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\Response;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Routing\Catalog\RoutesCatalog;
use PHPdot\Routing\Route\RouteScope;
use PHPdot\Routing\Router;
use PHPdot\Routing\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class RoutesCatalogTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = $this->routerWith(static function (Router $router): void {
            $router->get('/mail/{id:uuid}', static fn(): ResponseInterface => new Response())->name('mail.open')->expose();
            $router->get('/calendar', static fn(): ResponseInterface => new Response())->name('calendar')->expose();
            $router->get('/notes/{id:uuid|sealed}', static fn(): ResponseInterface => new Response())->name('notes.show')->seals('notes.note')->expose();
            $router->get('/admin', static fn(): ResponseInterface => new Response())->name('admin');
            $router->get('/inbox', static fn(): ResponseInterface => new Response())->name('apps:inbox')->expose()
                ->scope(new RouteScope('apps')->host('apps.net5.example'));
        });
    }

    #[Test]
    public function theLinkCarriesAHashOfTheContent(): void
    {
        self::assertMatchesRegularExpression('#^https://net5\.example/routes-[0-9a-f]{16}\.js$#', $this->router->url('phpdot:routes'));
        self::assertSame($this->router->url('phpdot:routes'), $this->router->url('phpdot:routes'));
    }

    #[Test]
    public function theScriptInstallsTheExposedRoutesByName(): void
    {
        $response = $this->get($this->router, $this->router->getUrlGenerator()->path('phpdot:routes'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/javascript; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            'window.phpdot=window.phpdot||{};window.phpdot.routes={'
            . '"apps:inbox":"https://apps.net5.example/inbox",'
            . '"calendar":"https://net5.example/calendar",'
            . '"mail.open":"https://net5.example/mail/{id}",'
            . '"notes.show":"https://net5.example/notes/{id}"};' . "\n"
            . file_get_contents(dirname(__DIR__, 2) . '/resources/route.js'),
            (string) $response->getBody(),
        );
    }

    #[Test]
    public function theCurrentAddressIsKeptForeverAndAnOlderOneIsNotKeptAtAll(): void
    {
        $current = $this->get($this->router, $this->router->getUrlGenerator()->path('phpdot:routes'));
        $older = $this->get($this->router, '/routes-0123456789abcdef.js');

        self::assertSame('public, max-age=31536000, immutable', $current->getHeaderLine('Cache-Control'));
        self::assertSame(200, $older->getStatusCode());
        self::assertSame('no-store', $older->getHeaderLine('Cache-Control'));
        self::assertSame((string) $current->getBody(), (string) $older->getBody());
    }

    #[Test]
    public function anAddressThatIsNotAHashIsNotServed(): void
    {
        self::assertSame(404, $this->get($this->router, '/routes-latest.js')->getStatusCode());
        self::assertSame(404, $this->get($this->router, '/routes-0123456789abcdef.js.map')->getStatusCode());
    }

    #[Test]
    public function theHashChangesOnlyWhenTheRoutesDo(): void
    {
        $same = $this->routerWith(static function (Router $router): void {
            $router->get('/calendar', static fn(): ResponseInterface => new Response())->name('calendar')->expose();
        });
        $again = $this->routerWith(static function (Router $router): void {
            $router->get('/calendar', static fn(): ResponseInterface => new Response())->name('calendar')->expose();
        });
        $other = $this->routerWith(static function (Router $router): void {
            $router->get('/agenda', static fn(): ResponseInterface => new Response())->name('calendar')->expose();
        });

        self::assertSame($same->url('phpdot:routes'), $again->url('phpdot:routes'));
        self::assertNotSame($same->url('phpdot:routes'), $other->url('phpdot:routes'));
    }

    #[Test]
    public function aNameCannotCloseTheScript(): void
    {
        $router = $this->routerWith(static function (Router $router): void {
            $router->get('/x', static fn(): ResponseInterface => new Response())->name('</script><b>')->expose();
        });

        $body = (string) $this->get($router, $router->getUrlGenerator()->path('phpdot:routes'))->getBody();

        self::assertStringNotContainsString('</script>', $body);
    }

    #[Test]
    public function withNothingExposedTheMapIsAnEmptyObject(): void
    {
        $router = $this->routerWith(static function (): void {});

        self::assertStringContainsString('window.phpdot.routes={};', (string) $this->get($router, $router->getUrlGenerator()->path('phpdot:routes'))->getBody());
    }

    /**
     * @param callable(Router): void $declare
     */
    private function routerWith(callable $declare): Router
    {
        $router = new Router(new StubContainer(), new ResponseFactory());
        $router->setBaseUrl('https://net5.example');
        new RoutesCatalog(new ResponseFactory(), new ResponseFactory())->routes($router);
        $declare($router);

        return $router;
    }

    private function get(Router $router, string $path): ResponseInterface
    {
        return $router->handle(new ServerRequest('GET', $path, ['Host' => 'net5.example']));
    }
}
