<?php

declare(strict_types=1);

/**
 * A route's host may hold parameters, such as `{workspace}.net5.example`: each matches one lower-case label, comes
 * back beside the path's, and fills links from what is given, else from the current request's own value.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Tests\Integration;

use Closure;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Swoole\SwooleContextProvider;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\Response;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Http\Message\Stream;
use PHPdot\Routing\CurrentRoute;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Route\RouteGroup;
use PHPdot\Routing\Router;
use PHPdot\Routing\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

final class HostParametersTest extends TestCase
{
    #[Test]
    public function aHostParameterComesBackBesideThePathsAndNeverAsAHandlerArgument(): void
    {
        $router = $this->router();
        $seen = [];
        $router->group('', static function (RouteGroup $group) use (&$seen): void {
            $group->get('/notes/{id:int}', static function (ServerRequestInterface $request, int ...$arguments) use (&$seen): ResponseInterface {
                $seen = [
                    'arguments' => $arguments,
                    'attribute' => $request->getAttribute('workspace'),
                    'params' => $request->getAttribute(Router::ROUTE_PARAMS_ATTRIBUTE),
                ];

                return new Response();
            });
        })->host('{workspace}.net5.example');

        $response = $router->handle(new ServerRequest('GET', '/notes/7', ['Host' => 'acme.net5.example']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['arguments' => [7], 'attribute' => 'acme', 'params' => ['id' => 7, 'workspace' => 'acme']], $seen);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function hosts(): iterable
    {
        yield 'one label' => ['acme.net5.example', 200];
        yield 'upper case is read in lower case' => ['ACME.net5.example', 200];
        yield 'a dot inside the value' => ['a.acme.net5.example', 404];
        yield 'the bare base' => ['net5.example', 404];
        yield 'another base' => ['acme.evil.example', 404];
        yield 'a port the pattern does not name' => ['acme.net5.example:8443', 404];
        yield 'not a label' => ['-acme.net5.example', 404];
    }

    #[Test]
    #[DataProvider('hosts')]
    public function aHostParameterMatchesOneLabelOnly(string $host, int $status): void
    {
        $router = $this->router();
        $router->get('/', static fn(): ResponseInterface => new Response())->host('{workspace}.net5.example');

        self::assertSame($status, $router->handle(new ServerRequest('GET', '/', ['Host' => $host]))->getStatusCode());
    }

    #[Test]
    public function onePathIsServedOnEachHostByTheMostPreciseRouteItsHostMatches(): void
    {
        $router = $this->router();
        $answer = static fn(string $who): Closure => static fn(): ResponseInterface => new Response(200, [], Stream::create($who));
        $router->get('/', $answer('anywhere'));
        $router->get('/', $answer('workspace'))->host('{workspace}.net5.example');
        $router->get('/', $answer('site'))->host('net5.example');
        $router->get('/', $answer('www'))->host('www.net5.example');

        $served = [];

        foreach (['net5.example', 'acme.net5.example', 'www.net5.example', 'other.example', 'a.b.net5.example'] as $host) {
            $served[$host] = (string) $router->handle(new ServerRequest('GET', '/', ['Host' => $host]))->getBody();
        }

        self::assertSame(['net5.example' => 'site', 'acme.net5.example' => 'workspace', 'www.net5.example' => 'www', 'other.example' => 'anywhere', 'a.b.net5.example' => 'anywhere'], $served);
    }

    #[Test]
    public function aPathIsRefusedTwiceOnOneHostAndTwiceWithNoHost(): void
    {
        foreach ([['net5.example', 'NET5.example'], [null, null], ['{workspace}.net5.example', '{workspace}.net5.example'], ['{workspace}.net5.example', '{team}.net5.example']] as [$first, $second]) {
            $router = $this->router();
            $router->get('/same', static fn(): ResponseInterface => new Response())->hosts($first === null ? [] : [$first]);
            $router->post('/same', static fn(): ResponseInterface => new Response())->host('elsewhere.example');
            $router->get('/same', static fn(): ResponseInterface => new Response())->hosts($second === null ? [] : [$second]);

            try {
                $router->handle(new ServerRequest('GET', '/same', ['Host' => 'net5.example']));
                self::fail('A second GET /same on ' . ($first ?? 'no host') . ' was served.');
            } catch (RoutingException $refused) {
                self::assertStringContainsString('Duplicate route: GET /same', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aWildcardSlotHasOneNameOnEveryHost(): void
    {
        $router = $this->router();
        $router->get('/files/{path:*}', static fn(): ResponseInterface => new Response())->host('net5.example');
        $router->get('/files/{rest:*}', static fn(): ResponseInterface => new Response())->host('{workspace}.net5.example');

        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage("names its wildcard 'rest' where another route on this path names it 'path'");

        $router->handle(new ServerRequest('GET', '/files/a/b', ['Host' => 'net5.example']));
    }

    #[Test]
    public function aTypedHostParameterIsCastAndAnExactHostStillMatchesAsBefore(): void
    {
        $router = $this->router();
        $seen = null;
        $router->get('/', static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
            $seen = $request->getAttribute('shard');

            return new Response();
        })->host('{shard:int}.net5.example');
        $router->get('/exact', static fn(): ResponseInterface => new Response())->host('net5.example:8443');

        $router->handle(new ServerRequest('GET', '/', ['Host' => '12.net5.example']));

        self::assertSame(12, $seen);
        self::assertSame(404, $router->handle(new ServerRequest('GET', '/', ['Host' => 'twelve.net5.example']))->getStatusCode());
        self::assertSame(200, $router->handle(new ServerRequest('GET', '/exact', ['Host' => 'net5.example:8443']))->getStatusCode());
    }

    #[Test]
    public function aNameInTheHostAndThePathIsRefused(): void
    {
        $router = $this->router();
        $router->get('/{workspace}', static fn(): ResponseInterface => new Response())->host('{workspace}.net5.example');

        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage("names 'workspace' in its host and in its path");

        $router->compile();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedHosts(): iterable
    {
        yield 'a label mixing text and a parameter' => ['w-{workspace}.net5.example'];
        yield 'an optional parameter' => ['{workspace?}.net5.example'];
        yield 'a wildcard' => ['{workspace:*}.net5.example'];
        yield 'a sealed parameter' => ['{workspace:uuid|sealed}.net5.example'];
        yield 'one name twice' => ['{workspace}.{workspace}.net5.example'];
    }

    #[Test]
    #[DataProvider('refusedHosts')]
    public function whatAHostLabelCannotBeIsRefusedWhenTheRoutesAreCompiled(string $host): void
    {
        $router = $this->router();
        $router->get('/', static fn(): ResponseInterface => new Response())->host($host);

        $this->expectException(RoutingException::class);

        $router->compile();
    }

    #[Test]
    public function aHostPatternBesideAnotherHostIsRefused(): void
    {
        $router = $this->router();
        $router->get('/', static fn(): ResponseInterface => new Response())->hosts(['{workspace}.net5.example', 'net5.example']);

        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage('has a host pattern and other hosts');

        $router->compile();
    }

    #[Test]
    public function anExactHostIsMatchedWhateverItsCase(): void
    {
        $router = $this->router();
        $router->get('/', static fn(): ResponseInterface => new Response())->host('net5.example');

        self::assertSame(200, $router->handle(new ServerRequest('GET', '/', ['Host' => 'NET5.Example']))->getStatusCode());
    }

    #[Test]
    public function aLinkTakesTheValueGivenElseTheCurrentRequestsElseThrows(): void
    {
        $current = new CurrentRoute();
        $container = new StubContainer();
        $container->set(CurrentRoute::class, $current);
        $router = new Router($container, new ResponseFactory());
        $router->get('/notes/{id}', static fn(): ResponseInterface => new Response())->host('{workspace}.net5.example')->name('notes.show');
        $router->get('/here', static fn(): ResponseInterface => new Response())->host('{workspace}.net5.example');

        try {
            $router->url('notes.show', ['id' => 'n1']);
            self::fail('A link with no value for its host was built.');
        } catch (RoutingException $missing) {
            self::assertStringContainsString("Route 'notes.show' needs the host parameter 'workspace'", $missing->getMessage());
        }

        $router->handle(new ServerRequest('GET', '/here', ['Host' => 'acme.net5.example']));

        self::assertSame('https://acme.net5.example/notes/n1', $router->url('notes.show', ['id' => 'n1']));
        self::assertSame('https://other.net5.example/notes/n1', $router->url('notes.show', ['id' => 'n1', 'workspace' => 'other']));
        self::assertSame('https://acme.net5.example/here', $current->url());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignValues(): iterable
    {
        yield 'a dot' => ['evil.com'];
        yield 'a slash' => ['evil.com/'];
        yield 'upper case' => ['Acme'];
        yield 'an at sign' => ['me@evil'];
    }

    #[Test]
    #[DataProvider('foreignValues')]
    public function aValueThatIsNotOneLabelNeverBuildsALink(string $value): void
    {
        $router = $this->router();
        $router->get('/', static fn(): ResponseInterface => new Response())->host('{workspace}.net5.example')->name('home');

        $this->expectException(RoutingException::class);

        $router->url('home', ['workspace' => $value]);
    }

    #[Test]
    public function twoRequestsAtOnceOnTwoWorkspacesEachLinkToTheirOwn(): void
    {
        $container = new ContainerBuilder()->withContextProvider(new SwooleContextProvider())->build();
        $router = new Router($container, new ResponseFactory());
        $router->get('/notes', static function () use ($router): ResponseInterface {
            Coroutine::sleep(0.02);

            return new Response(200, [], Stream::create($router->url('notes.show', ['id' => 'n1'])));
        })->host('{workspace}.net5.example');
        $router->get('/notes/{id}', static fn(): ResponseInterface => new Response())->host('{workspace}.net5.example')->name('notes.show');
        $router->compile();
        $links = [];

        Coroutine\run(static function () use ($router, &$links): void {
            $done = new Channel(2);

            foreach (['acme', 'other'] as $workspace) {
                Coroutine::create(static function () use ($router, $workspace, $done): void {
                    $response = $router->handle(new ServerRequest('GET', '/notes', ['Host' => $workspace . '.net5.example']));
                    $done->push([$workspace, (string) $response->getBody()]);
                });
            }

            for ($i = 0; $i < 2; $i++) {
                $answer = $done->pop(2.0);

                if (is_array($answer) && is_string($answer[0] ?? null)) {
                    $links[$answer[0]] = $answer[1] ?? null;
                }
            }
        });

        ksort($links);

        self::assertSame(['acme' => 'https://acme.net5.example/notes/n1', 'other' => 'https://other.net5.example/notes/n1'], $links);
    }

    #[Test]
    public function theCatalogCarriesTheHostPatternForThePageToFill(): void
    {
        $router = $this->router();
        $router->get('/notes/{id:uuid}', static fn(): ResponseInterface => new Response())->host('{workspace:slug}.net5.example')->name('notes.show')->expose();

        self::assertSame(['notes.show' => 'https://{workspace:slug}.net5.example/notes/{id:uuid}'], $router->exposed());
    }

    private function router(): Router
    {
        return new Router(new StubContainer(), new ResponseFactory());
    }
}
