<?php

declare(strict_types=1);

/**
 * An id in a URL is sealed: the router opens it before the controller, route() seals it, and
 * what does not open, or opens to something that is not an id, is a 404 that reaches nothing.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Tests\Integration;

use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\Response;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Route\RouteGroup;
use PHPdot\Routing\Router;
use PHPdot\Routing\Tests\Stubs\StubContainer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SealedIdsTest extends TestCase
{
    private const string NOTE = '01a23ebe-4718-7c62-9bf1-0a67ff06236b';

    private StubContainer $container;

    private Crypto $crypto;

    private Router $router;

    /** @var list<mixed> What reached a controller or a middleware */
    private array $reached = [];

    protected function setUp(): void
    {
        $this->container = new StubContainer();
        $this->crypto = new Crypto(new CryptoConfig(key: 'a-test-key-a-test-key-a-test-key-a-test-key'));
        $this->container->set(CipherInterface::class, $this->crypto);
        $this->router = new Router($this->container, new ResponseFactory());

        $show = function (ServerRequestInterface $request): ResponseInterface {
            $this->reached[] = $request->getAttribute('id') ?? $request->getAttribute('number');

            return new Response(200, [], 'ok');
        };
        $guard = function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            $this->reached[] = 'middleware';

            return $next->handle($request);
        };

        $this->router->get('/notes/{id:uuid|sealed}', $show)->name('notes.show')->seals('notes.note')->middleware($guard)->expose();
        $this->router->get('/notes/{id:uuid|sealed}/edit', $show)->name('notes.edit')->seals('notes.note');
        $this->router->delete('/notes/{id:uuid|sealed}', $show)->name('notes.delete')->seals('notes.note');
        $this->router->get('/notes/new', static fn(): ResponseInterface => new Response(200, [], 'new'))->name('notes.new');
        $this->router->get('/notes/{slug:slug}', static function (ServerRequestInterface $request): ResponseInterface {
            $slug = $request->getAttribute('slug');
            self::assertIsString($slug);

            return new Response(200, [], 'slug ' . $slug);
        });
        $this->router->get('/invoices/{number:int|sealed}', $show)->name('invoices.show')->seals(['number' => 'billing.invoice']);
        $this->router->get('/pages/{page:int}', static function (ServerRequestInterface $request): ResponseInterface {
            $page = $request->getAttribute('page');
            self::assertIsInt($page);

            return new Response(200, [], 'page ' . $page);
        })->name('pages');
    }

    #[Test]
    public function aGeneratedUrlHidesTheIdAndTheControllerGetsItBack(): void
    {
        $path = $this->router->getUrlGenerator()->path('notes.show', ['id' => self::NOTE]);

        self::assertStringStartsWith('/notes/', $path);
        self::assertStringNotContainsString(self::NOTE, $path);
        self::assertNotSame($path, $this->router->getUrlGenerator()->path('notes.show', ['id' => self::NOTE]));
        self::assertSame(200, $this->get($path)->getStatusCode());
        self::assertSame(['middleware', self::NOTE], $this->reached);
    }

    #[Test]
    public function aSealedIntReachesTheControllerAsAnInt(): void
    {
        $path = $this->router->getUrlGenerator()->path('invoices.show', ['number' => 42]);

        self::assertSame(200, $this->get($path)->getStatusCode());
        self::assertSame([42], $this->reached);
    }

    #[Test]
    public function oneSealedIdWorksOnEveryRouteOfTheSameThing(): void
    {
        $sealed = $this->crypto->encrypt(self::NOTE, 'notes.note');

        self::assertSame(200, $this->get("/notes/{$sealed}")->getStatusCode());
        self::assertSame(200, $this->get("/notes/{$sealed}/edit")->getStatusCode());
        self::assertSame(200, $this->router->handle(new ServerRequest('DELETE', "/notes/{$sealed}", ['Host' => 'localhost']))->getStatusCode());
        self::assertSame(['middleware', self::NOTE, self::NOTE, self::NOTE], $this->reached);
    }

    #[Test]
    public function whatDoesNotOpenIsNotFoundAndReachesNothing(): void
    {
        $sealed = $this->crypto->encrypt(self::NOTE, 'notes.note');
        $tampered = substr($sealed, 0, -2) . (str_ends_with($sealed, 'AA') ? 'BB' : 'AA');

        self::assertSame(404, $this->get('/notes/' . self::NOTE . '/edit')->getStatusCode(), 'the plain id');
        self::assertSame(404, $this->get("/notes/{$tampered}/edit")->getStatusCode(), 'a changed token');
        self::assertSame(404, $this->get('/notes/' . $this->crypto->encrypt(self::NOTE, 'billing.invoice') . '/edit')->getStatusCode(), 'sealed for another thing');
        self::assertSame(404, $this->get('/notes/v1.1.garbage/edit')->getStatusCode(), 'garbage');
        self::assertSame([], $this->reached);
    }

    #[Test]
    public function whatOpensToSomethingThatIsNotAnIdIsNotFound(): void
    {
        self::assertSame(404, $this->get('/notes/' . $this->crypto->encrypt('1 OR 1=1', 'notes.note') . '/edit')->getStatusCode());
        self::assertSame(404, $this->get('/notes/' . $this->crypto->encrypt(self::NOTE . "\n", 'notes.note') . '/edit')->getStatusCode());
        self::assertSame(404, $this->get('/invoices/' . $this->crypto->encrypt(self::NOTE, 'billing.invoice'))->getStatusCode());
        self::assertSame([], $this->reached);
    }

    #[Test]
    public function routesBesideASealedOneStillAnswer(): void
    {
        self::assertSame('new', (string) $this->get('/notes/new')->getBody());
        self::assertSame('slug my-first-note', (string) $this->get('/notes/my-first-note')->getBody());
        self::assertSame('page 3', (string) $this->get('/pages/3')->getBody());
        self::assertSame('/pages/3', $this->router->getUrlGenerator()->path('pages', ['page' => 3]));
    }

    #[Test]
    public function aSealedRouteAnsweringAnotherMethodIsSaidSoOnlyForAnIdThatOpens(): void
    {
        $sealed = $this->crypto->encrypt(self::NOTE, 'notes.note');

        self::assertSame(405, $this->router->handle(new ServerRequest('PUT', "/notes/{$sealed}", ['Host' => 'localhost']))->getStatusCode());
        self::assertSame(404, $this->router->handle(new ServerRequest('PUT', '/notes/v1.1.garbage', ['Host' => 'localhost']))->getStatusCode());
    }

    #[Test]
    public function aValueThatIsNotTheDeclaredTypeIsNeverSealedIntoAUrl(): void
    {
        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage("'id'");

        $this->router->getUrlGenerator()->path('notes.show', ['id' => 'not-a-uuid']);
    }

    #[Test]
    public function thePageKeepsItsTemplateAndFillsInTheSealedIdItWasGiven(): void
    {
        self::assertSame(['notes.show' => '/notes/{id:uuid|sealed}'], $this->router->exposed());
    }

    #[Test]
    public function aSealedParameterMustSayWhatItCarriesAndWhatThingItIs(): void
    {
        foreach ([
            'no type' => static fn(Router $router) => $router->get('/a/{id|sealed}', static fn() => null)->seals('notes.note'),
            'unknown type' => static fn(Router $router) => $router->get('/a/{id:uid|sealed}', static fn() => null)->seals('notes.note'),
            'a catch-all' => static fn(Router $router) => $router->get('/a/{id:*|sealed}', static fn() => null)->seals('notes.note'),
            'no purpose' => static fn(Router $router) => $router->get('/a/{id:int|sealed}', static fn() => null),
            'one purpose for two sealed parameters' => static fn(Router $router) => $router->get('/w/{workspace:uuid|sealed}/n/{id:uuid|sealed}', static fn() => null)->seals('notes.note'),
            'purpose for another parameter' => static fn(Router $router) => $router->get('/a/{id:int|sealed}', static fn() => null)->seals(['other' => 'notes.note']),
        ] as $case => $register) {
            $router = new Router($this->container, new ResponseFactory());

            try {
                $register($router);
                $router->compile();
                self::fail("{$case} was accepted");
            } catch (RoutingException $refused) {
                self::assertNotSame('', $refused->getMessage(), $case);
            }
        }
    }

    #[Test]
    public function twoSealedParametersEachOpenOnlyForTheirOwnThing(): void
    {
        $this->router->get('/w/{workspace:uuid|sealed}/n/{id:uuid|sealed}', function (ServerRequestInterface $request): ResponseInterface {
            $workspace = $request->getAttribute('workspace');
            $id = $request->getAttribute('id');
            self::assertIsString($workspace);
            self::assertIsString($id);
            $this->reached[] = $workspace . ' ' . $id;

            return new Response(200);
        })->name('workspace.note')->seals(['workspace' => 'notes.workspace', 'id' => 'notes.note']);

        $workspace = '0198c0de-0000-7000-8000-000000000001';
        $path = $this->router->getUrlGenerator()->path('workspace.note', ['workspace' => $workspace, 'id' => self::NOTE]);
        $note = $this->crypto->encrypt(self::NOTE, 'notes.note');

        self::assertSame(200, $this->get($path)->getStatusCode());
        self::assertSame(404, $this->get("/w/{$note}/n/{$note}")->getStatusCode(), 'a note id where the workspace goes');
        self::assertSame([$workspace . ' ' . self::NOTE], $this->reached);
    }

    #[Test]
    public function aGroupNamesThePurposeOfItsRoutesOnce(): void
    {
        $this->router->group('/tasks', function (RouteGroup $group): void {
            $show = function (ServerRequestInterface $request): ResponseInterface {
                $this->reached[] = $request->getAttribute('id');

                return new Response(200);
            };

            $group->addRoute('GET', '/', static fn(): ResponseInterface => new Response(200))->name('tasks.index');
            $group->addRoute('GET', '/{id:uuid|sealed}', $show)->name('tasks.show');
            $group->group('/{id:uuid|sealed}', static function (RouteGroup $inner) use ($show): void {
                $inner->addRoute('GET', '/edit', $show)->name('tasks.edit');
            });
        })->seals('tasks.task');

        $sealed = $this->crypto->encrypt(self::NOTE, 'tasks.task');

        self::assertSame(200, $this->get("/tasks/{$sealed}")->getStatusCode());
        self::assertSame(200, $this->get("/tasks/{$sealed}/edit")->getStatusCode());
        self::assertSame(200, $this->get('/tasks')->getStatusCode());
        self::assertSame(200, $this->get($this->router->getUrlGenerator()->path('tasks.edit', ['id' => self::NOTE]))->getStatusCode());
        self::assertSame(404, $this->get('/tasks/' . $this->crypto->encrypt(self::NOTE, 'notes.note'))->getStatusCode());
    }

    #[Test]
    public function aRoutesOwnPurposeWinsOverItsGroupsAndAnInnerGroupWinsOverAnOuterOne(): void
    {
        $handler = static fn(): ResponseInterface => new Response(200);

        $this->router->group('/desk', static function (RouteGroup $group) use ($handler): void {
            $group->addRoute('GET', '/a/{id:int|sealed}', $handler);
            $group->addRoute('GET', '/b/{id:int|sealed}', $handler)->seals('desk.own');
            $group->group('/c', static function (RouteGroup $inner) use ($handler): void {
                $inner->addRoute('GET', '/{id:int|sealed}', $handler);
            })->seals('desk.inner');
        })->seals('desk.outer');

        foreach (['a' => 'desk.outer', 'b' => 'desk.own', 'c' => 'desk.inner'] as $path => $purpose) {
            self::assertSame(200, $this->get("/desk/{$path}/" . $this->crypto->encrypt('7', $purpose))->getStatusCode(), $path);
        }

        self::assertSame(404, $this->get('/desk/b/' . $this->crypto->encrypt('7', 'desk.outer'))->getStatusCode());
        self::assertSame(404, $this->get('/desk/c/' . $this->crypto->encrypt('7', 'desk.outer'))->getStatusCode());
    }

    #[Test]
    public function aGroupsSinglePurposeDoesNotCoverARouteWithTwoSealedParameters(): void
    {
        $this->router->group('/w', static function (RouteGroup $group): void {
            $group->addRoute('GET', '/{workspace:uuid|sealed}/n/{id:uuid|sealed}', static fn(): ResponseInterface => new Response(200));
        })->seals('notes.note');

        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage('name the purpose of each');

        $this->router->compile();
    }

    #[Test]
    public function aPurposeNamedWhereNothingIsSealedIsAMistakeShownAtBoot(): void
    {
        $handler = static fn(): ResponseInterface => new Response(200);

        foreach ([
            'a route with no sealed parameter' => static function (Router $router) use ($handler): void {
                $router->get('/plain/{id:int}', $handler)->seals('notes.note');
                $router->compile();
            },
            'a route naming a parameter it does not seal' => static function (Router $router) use ($handler): void {
                $router->get('/x/{id:int|sealed}/{page:int}', $handler)->seals(['id' => 'notes.note', 'page' => 'notes.page']);
                $router->compile();
            },
            'a group none of whose routes seals a parameter' => static function (Router $router) use ($handler): void {
                $router->group('/plain', static function (RouteGroup $group) use ($handler): void {
                    $group->addRoute('GET', '/{id:int}', $handler);
                })->seals('notes.note');
            },
            'a group with an empty purpose' => static function (Router $router) use ($handler): void {
                $router->group('/g', static function (RouteGroup $group) use ($handler): void {
                    $group->addRoute('GET', '/{id:int|sealed}', $handler);
                })->seals('');
            },
        ] as $case => $register) {
            try {
                $register(new Router($this->container, new ResponseFactory()));
                self::fail("{$case} was accepted");
            } catch (RoutingException $refused) {
                self::assertStringContainsString('seals', $refused->getMessage(), $case);
            }
        }
    }

    #[Test]
    public function withoutACipherASealedRouteFailsLoudlyNeverAsNotFound(): void
    {
        $router = new Router(new StubContainer(), new ResponseFactory());
        $router->get('/notes/{id:uuid|sealed}', static fn(): ResponseInterface => new Response(200))->name('notes.show')->seals('notes.note');

        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage('CipherInterface');

        $router->handle(new ServerRequest('GET', '/notes/v1.1.anything', ['Host' => 'localhost']));
    }

    private function get(string $path): ResponseInterface
    {
        return $this->router->handle(new ServerRequest('GET', $path, ['Host' => 'localhost']));
    }
}
