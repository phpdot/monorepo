<?php

declare(strict_types=1);

/**
 * Every route answers to a guard: a permission, a signed-in reader, an explicit public mark, or the fallback.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Iam\Authorization\Contract\AuthorizerInterface;
use PHPdot\Iam\Authorization\IamResource;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Exception\AuthorizationDeniedException;
use PHPdot\Iam\Exception\NoIdentityException;
use PHPdot\Iam\Exception\NotSignedIn;
use PHPdot\Iam\Http\PermissionMiddleware;
use PHPdot\Iam\Http\Refusal;
use PHPdot\Iam\Http\RequireGuest;
use PHPdot\Iam\Http\RequireSignedIn;
use PHPdot\Iam\Http\RouteGuards;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Types\ClientIdentity;
use PHPdot\Iam\Identities\Types\GuestIdentity;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\RecordingTracer;
use PHPdot\Routing\Route\RouteGroup;
use PHPdot\Routing\Router;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class RouteGuardsTest extends TestCase
{
    private const string BROWSER = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    #[Test]
    public function aRouteMarkedPublicLetsAGuestThrough(): void
    {
        self::assertSame(204, $this->ask(new GuestIdentity(), 'GET', '/open')->getStatusCode());
    }

    #[Test]
    public function aDoorForTheGuestIsAGuardThatLetsOnlyTheGuestThrough(): void
    {
        self::assertSame(204, $this->ask(new GuestIdentity(), 'GET', '/signup')->getStatusCode());

        $sent = $this->ask(new UserIdentity('alice'), 'GET', '/signup');

        self::assertSame([303, 'https://app.test/'], [$sent->getStatusCode(), $sent->getHeaderLine('Location')]);
    }

    #[Test]
    public function aRouteWithNoGuardAsksForSomeoneReal(): void
    {
        self::assertSame(204, $this->ask(new UserIdentity('alice'), 'GET', '/bare')->getStatusCode());
        self::assertSame(204, $this->ask(new ClientIdentity('key-7'), 'POST', '/bare')->getStatusCode(), 'an API client is someone real');

        $response = $this->ask(new GuestIdentity(), 'GET', '/bare');

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('https://app.test/signin?return=%2Fbare', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function aGuestAskingARouteWithNoGuardForAnythingButAPageIsRefusedWith401(): void
    {
        $this->expectException(NotSignedIn::class);

        $this->ask(new GuestIdentity(), 'POST', '/bare');
    }

    #[Test]
    public function anApiClientReadingAnUnguardedOrGuardedRouteWithoutASessionGets401NotARedirect(): void
    {
        foreach (['/bare', '/account', '/hr'] as $path) {
            try {
                $this->ask(new GuestIdentity(), 'GET', $path, accept: 'application/json');
                self::fail("{$path} redirected an API client");
            } catch (NotSignedIn $refused) {
                self::assertSame(401, $refused->getStatusCode());
            }
        }
    }

    #[Test]
    public function anAjaxPostWithoutASessionGets401(): void
    {
        $this->expectException(NotSignedIn::class);

        $this->ask(new GuestIdentity(), 'POST', '/hr/7', accept: 'application/json');
    }

    #[Test]
    public function aSignedInRouteLetsAnyoneRealThroughWhateverTheyHold(): void
    {
        self::assertSame(204, $this->ask(new UserIdentity('nobody-special'), 'GET', '/account')->getStatusCode());
        self::assertSame(303, $this->ask(new GuestIdentity(), 'GET', '/account')->getStatusCode());
    }

    #[Test]
    public function aPermissionRouteLetsTheHolderThrough(): void
    {
        self::assertSame(204, $this->ask(new UserIdentity('alice'), 'GET', '/hr', ['hr.employee.view'])->getStatusCode());
    }

    #[Test]
    public function aGuestAtAPermissionRouteIsSentToSignIn(): void
    {
        $response = $this->ask(new GuestIdentity(), 'GET', '/hr');

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('https://app.test/signin?return=%2Fhr', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function someoneSignedInWithoutTheGrantIsRefusedWith403AndNeverSentToSignIn(): void
    {
        $tracer = new RecordingTracer();

        try {
            $this->ask(new UserIdentity('bob'), 'GET', '/hr', [], $tracer);
            self::fail('the route was reached without its permission');
        } catch (AuthorizationDeniedException $refused) {
            self::assertSame(403, $refused->getStatusCode());
        }

        self::assertSame([['channel' => 'security', 'level' => 'notice', 'message' => 'access.denied', 'context' => ['method' => 'GET', 'path' => '/hr', 'required' => ['hr.employee.view']]]], $tracer->logs);
    }

    #[Test]
    public function aRouteAskingForSeveralPermissionsNeedsThemAll(): void
    {
        self::assertSame(204, $this->ask(new UserIdentity('alice'), 'POST', '/hr/7', ['hr.employee.view', 'hr.employee.edit'])->getStatusCode());

        $this->expectException(AuthorizationDeniedException::class);

        $this->ask(new UserIdentity('bob'), 'POST', '/hr/7', ['hr.employee.view']);
    }

    #[Test]
    public function aGuardOnAGroupGuardsEveryRouteInside(): void
    {
        self::assertSame(204, $this->ask(new UserIdentity('alice'), 'GET', '/payroll/runs', ['hr.payroll.view'])->getStatusCode());

        $this->expectException(AuthorizationDeniedException::class);

        $this->ask(new UserIdentity('bob'), 'GET', '/payroll/runs', ['hr.employee.view']);
    }

    #[Test]
    public function theSignedInMiddlewareNamedByClassCountsAsTheRoutesGuard(): void
    {
        self::assertSame(204, $this->ask(new UserIdentity('alice'), 'GET', '/classic')->getStatusCode());
        self::assertSame(303, $this->ask(new GuestIdentity(), 'GET', '/classic')->getStatusCode());
    }

    #[Test]
    public function aGuardThatRunsWithoutTheRouteGuardsMiddlewareIsAWiringBug(): void
    {
        $router = new Router(new ArrayContainer([]), new ResponseFactory());
        $router->get('/hr', static fn(): ResponseInterface => new Response(204))->middleware(PermissionMiddleware::require('hr.employee.view'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A guarded route ran without RouteGuards: register it as a middleware of the router.');

        $router->handle(new ServerRequest('GET', 'https://app.test/hr'));
    }

    #[Test]
    public function aRouteReachedBeforeAnyIdentityWasSetIsABug(): void
    {
        $this->expectException(NoIdentityException::class);

        $this->ask(null, 'GET', '/bare');
    }

    /**
     * @param list<string> $held
     */
    private function ask(IdentityInterface|null $identity, string $method, string $path, array $held = [], RecordingTracer|null $tracer = null, string|null $accept = self::BROWSER): ResponseInterface
    {
        $context = new IdentityContext();
        $context->setCurrent($identity);

        $authorizer = new class ($context, $held) implements AuthorizerInterface {
            /**
             * @param list<string> $held
             */
            public function __construct(
                private readonly IdentityContext $context,
                private readonly array $held,
            ) {}

            public function has(string $permission): bool
            {
                return in_array($permission, $this->held, true);
            }

            public function hasAny(array $permissions): bool
            {
                return array_intersect($permissions, $this->held) !== [];
            }

            public function hasAll(array $permissions): bool
            {
                return $permissions !== [] && array_diff($permissions, $this->held) === [];
            }

            public function can(string $policy, IdentityInterface $identity, IamResource $resource): bool
            {
                return false;
            }

            public function identity(): IdentityInterface
            {
                return $this->context->identity();
            }
        };

        $entries = $tracer === null ? [] : [TracerInterface::class => $tracer];
        $late = new class {
            public Router|null $router = null;
        };
        $container = new class ($entries, $late) implements \Psr\Container\ContainerInterface {
            /**
             * @param array<string, object> $entries
             * @param object{router: Router|null} $late
             */
            public function __construct(
                private array $entries,
                private readonly object $late,
            ) {}

            public function get(string $id): object
            {
                return $this->entries[$id] ?? ($id === Router::class && $this->late->router !== null ? $this->late->router : throw new RuntimeException("Nothing is bound to {$id}."));
            }

            public function has(string $id): bool
            {
                return isset($this->entries[$id]) || ($id === Router::class && $this->late->router !== null);
            }

            public function bind(string $id, object $entry): void
            {
                $this->entries[$id] = $entry;
            }
        };

        $refusal = new Refusal(new Psr17Factory(), new IamConfig(), $container);
        $container->bind(RouteGuards::class, new RouteGuards($context, $authorizer, $refusal));
        $container->bind(RequireSignedIn::class, new RequireSignedIn($context, $refusal));
        $container->bind(RequireGuest::class, new RequireGuest($context, $refusal));

        $router = new Router($container, new ResponseFactory());
        $late->router = $router;
        $router->setBaseUrl('https://app.test');
        $router->middleware(RouteGuards::class);

        $reached = static fn(): ResponseInterface => new Response(204);

        $router->get('/signin', $reached)->name('auth.signin')->middleware(PermissionMiddleware::public());
        $router->get('/open', $reached)->middleware(PermissionMiddleware::public());
        $router->get('/bare', $reached);
        $router->post('/bare', $reached);
        $router->get('/account', $reached)->middleware(PermissionMiddleware::signedIn());
        $router->get('/hr', $reached)->middleware(PermissionMiddleware::require('hr.employee.view'));
        $router->post('/hr/{id}', $reached)->middleware(PermissionMiddleware::require('hr.employee.view', 'hr.employee.edit'));
        $router->get('/classic', $reached)->middleware(RequireSignedIn::class);
        $router->get('/', $reached)->name('home')->middleware(PermissionMiddleware::signedIn());
        $router->get('/signup', $reached)->middleware(RequireGuest::class);
        $router->group('/payroll', static function (RouteGroup $group) use ($reached): void {
            $group->get('/runs', $reached);
        })->middleware(PermissionMiddleware::require('hr.payroll.view'));

        return $router->handle(new ServerRequest($method, 'https://app.test' . $path, $accept === null ? [] : ['Accept' => $accept]));
    }
}
