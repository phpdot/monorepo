<?php

declare(strict_types=1);

/**
 * The HTTP edge: who is signed in on this request, who is let through, and where a person may be sent back to.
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
use PHPdot\Iam\Authentication\DefaultIdentityReconstructor;
use PHPdot\Iam\Authentication\SessionAuthenticator;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Exception\NoIdentityException;
use PHPdot\Iam\Exception\NotSignedIn;
use PHPdot\Iam\Http\IdentityMiddleware;
use PHPdot\Iam\Http\Refusal;
use PHPdot\Iam\Http\RequireGuest;
use PHPdot\Iam\Http\RequireSignedIn;
use PHPdot\Iam\Http\SafeReturn;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Types\GuestIdentity;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Tests\Support\ArrayContainer;
use PHPdot\Iam\Tests\Support\RecordingTracer;
use PHPdot\Iam\Tests\Unit\Authentication\ArraySession;
use PHPdot\Iam\Tests\Unit\Authentication\MemoryPendingAuthStore;
use PHPdot\Routing\Router;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SignedInEdgeTest extends TestCase
{
    private const string BROWSER = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    #[Test]
    public function theSignedInIdentityOfTheRequestIsPutOnTheContext(): void
    {
        $session = new ArraySession();
        $authenticator = new SessionAuthenticator($session, new DefaultIdentityReconstructor(), new MemoryPendingAuthStore());
        $context = new IdentityContext();
        $middleware = new IdentityMiddleware($authenticator, $context);

        $middleware->process(new ServerRequest('GET', 'https://app.test/'), self::handler());
        self::assertInstanceOf(GuestIdentity::class, $context->current(), 'a request nobody signed in to runs as the guest, never as nobody');

        $authenticator->authenticate(new UserIdentity('alice'));
        $middleware->process(new ServerRequest('GET', 'https://app.test/'), self::handler());
        self::assertSame('alice', $context->current()->id());

        $authenticator->deauthenticate();
        $middleware->process(new ServerRequest('GET', 'https://app.test/'), self::handler());
        self::assertInstanceOf(GuestIdentity::class, $context->current(), 'the context never keeps an identity the request does not have');
    }

    #[Test]
    public function aGuestIsNotSignedIn(): void
    {
        $this->expectException(NotSignedIn::class);

        self::guard(self::guest())->process(new ServerRequest('POST', 'https://app.test/mail/5'), self::handler());
    }

    #[Test]
    public function aGuardReachedBeforeAnyIdentityWasSetIsABug(): void
    {
        $this->expectException(NoIdentityException::class);

        self::guard(new IdentityContext())->process(new ServerRequest('GET', 'https://app.test/mail'), self::handler());
    }

    #[Test]
    public function aSignedInPersonGoesThrough(): void
    {
        $context = new IdentityContext();
        $context->setCurrent(new UserIdentity('alice'));

        self::assertSame(204, self::guard($context)->process(new ServerRequest('POST', 'https://app.test/mail/5'), self::handler())->getStatusCode());
    }

    #[Test]
    public function aPageRequestIsSentToTheSignInPageWithTheAddressToComeBackTo(): void
    {
        $tracer = new RecordingTracer();
        $response = self::guard(self::guest(), $tracer)->process(new ServerRequest('GET', 'https://attacker.test/mail/5?tab=2', ['Accept' => self::BROWSER]), self::handler());

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('https://app.test/signin?return=%2Fmail%2F5', $response->getHeaderLine('Location'), 'the host is the configured one, never the request\'s');
        self::assertSame([['channel' => 'security', 'level' => 'info', 'message' => 'access.signin_required', 'context' => ['method' => 'GET', 'path' => '/mail/5']]], $tracer->logs);
    }

    #[Test]
    public function anAddressThatDoesNotStayInsideTheSiteIsNotCarried(): void
    {
        $response = self::guard(self::guest())->process(new ServerRequest('GET', 'https://app.test/%2F%2Fevil.test/x', ['Accept' => self::BROWSER]), self::handler());

        self::assertSame('https://app.test/signin', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function anythingButAPageRequestIsRefusedWith401(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'] as $method) {
            try {
                self::guard(self::guest())->process(new ServerRequest($method, 'https://app.test/mail/5'), self::handler());
                self::fail("{$method} went through");
            } catch (NotSignedIn $refused) {
                self::assertSame([401, 'not_signed_in'], [$refused->getStatusCode(), $refused->getErrorCode()]);
            }
        }
    }

    #[Test]
    public function anApiClientReadingWithoutASessionIsRefusedWith401AndNeverRedirected(): void
    {
        foreach (['application/json', 'application/json, text/html;q=0.5', '*/*', ''] as $accept) {
            try {
                self::guard(self::guest())->process(new ServerRequest('GET', 'https://app.test/api/notes', $accept === '' ? [] : ['Accept' => $accept]), self::handler());
                self::fail("Accept [{$accept}] was redirected");
            } catch (NotSignedIn $refused) {
                self::assertSame(401, $refused->getStatusCode());
            }
        }
    }

    #[Test]
    public function anAjaxPostFromAPageIsRefusedWith401EvenWhenItAcceptsHtml(): void
    {
        $this->expectException(NotSignedIn::class);

        self::guard(self::guest())->process(new ServerRequest('POST', 'https://app.test/notes', ['Accept' => self::BROWSER, 'X-Requested-With' => 'XMLHttpRequest']), self::handler());
    }

    #[Test]
    public function onlyAPlainPathInsideTheSiteIsASafeReturn(): void
    {
        foreach (['/', '/mail/5', '/a-b_c.d~e/f', '/' . str_repeat('a', 400)] as $inside) {
            self::assertSame($inside, SafeReturn::inside($inside));
        }

        foreach (['', 'mail', '//evil.test', '/\\evil.test', 'https://evil.test/', '/mail?next=//evil.test', '/mail#x', '/a b', "/mail\n", '/%2f%2fevil.test', '/' . str_repeat('a', 401), null, 5, ['/mail']] as $outside) {
            self::assertNull(SafeReturn::inside($outside), json_encode($outside) . ' was taken as inside');
        }
    }

    private static function guest(): IdentityContext
    {
        $context = new IdentityContext();
        $context->setCurrent(new GuestIdentity());

        return $context;
    }

    #[Test]
    public function aDoorForTheGuestLetsTheGuestThroughAndSendsSomeoneSignedInHome(): void
    {
        foreach (['GET', 'POST'] as $method) {
            $request = new ServerRequest($method, 'https://app.test/signin', ['Accept' => self::BROWSER]);

            self::assertSame(204, self::guestDoor(self::as(new GuestIdentity()))->process($request, self::handler())->getStatusCode());

            $sent = self::guestDoor(self::as(new UserIdentity('alice')))->process($request, self::handler());

            self::assertSame([303, 'https://app.test/'], [$sent->getStatusCode(), $sent->getHeaderLine('Location')], $method);
        }
    }

    private static function as(GuestIdentity|UserIdentity $identity): IdentityContext
    {
        $context = new IdentityContext();
        $context->setCurrent($identity);

        return $context;
    }

    private static function guestDoor(IdentityContext $context): RequireGuest
    {
        $router = new Router(new ArrayContainer([]), new ResponseFactory());
        $router->setBaseUrl('https://app.test');
        $router->get('/', static fn(): ResponseInterface => new Response())->name('home');

        return new RequireGuest($context, new Refusal(new Psr17Factory(), new IamConfig(), new ArrayContainer([Router::class => $router])));
    }

    private static function guard(IdentityContext $context, RecordingTracer|null $tracer = null): RequireSignedIn
    {
        $router = new Router(new ArrayContainer([]), new ResponseFactory());
        $router->setBaseUrl('https://app.test');
        $router->get('/signin', static fn(): ResponseInterface => new Response())->name('auth.signin');

        return new RequireSignedIn($context, new Refusal(new Psr17Factory(), new IamConfig(), new ArrayContainer([Router::class => $router] + ($tracer === null ? [] : [TracerInterface::class => $tracer]))));
    }

    private static function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(204);
            }
        };
    }
}
