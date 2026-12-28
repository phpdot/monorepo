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
use PHPdot\Iam\Http\Contract\SignedInPlaceInterface;
use PHPdot\Iam\Http\IdentityMiddleware;
use PHPdot\Iam\Http\Refusal;
use PHPdot\Iam\Http\RequireGuest;
use PHPdot\Iam\Http\RequireSignedIn;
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
    public function aGuestAskingForAPageIsRefusedTooAndTheRefusalIsNoted(): void
    {
        $tracer = new RecordingTracer();

        try {
            self::guard(self::guest(), $tracer)->process(new ServerRequest('GET', 'https://app.test/mail/5?tab=2', ['Accept' => self::BROWSER]), self::handler());
            self::fail('a guest was let through, or sent somewhere');
        } catch (NotSignedIn $refused) {
            self::assertSame([401, 'not_signed_in'], [$refused->getStatusCode(), $refused->getErrorCode()]);
        }

        self::assertSame([['channel' => 'security', 'level' => 'info', 'message' => 'access.signin_required', 'context' => ['method' => 'GET', 'path' => '/mail/5']]], $tracer->logs);
    }

    #[Test]
    public function anythingAGuestAsksForIsRefusedWith401(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'] as $method) {
            try {
                self::guard(self::guest())->process(new ServerRequest($method, 'https://app.test/mail/5'), self::handler());
                self::fail("{$method} went through");
            } catch (NotSignedIn $refused) {
                self::assertSame([401, 'not_signed_in'], [$refused->getStatusCode(), $refused->getErrorCode()]);
            }
        }

        foreach (['application/json', 'application/json, text/html;q=0.5', '*/*', ''] as $accept) {
            try {
                self::guard(self::guest())->process(new ServerRequest('GET', 'https://app.test/api/notes', $accept === '' ? [] : ['Accept' => $accept]), self::handler());
                self::fail("Accept [{$accept}] went through");
            } catch (NotSignedIn $refused) {
                self::assertSame(401, $refused->getStatusCode());
            }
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

    #[Test]
    public function someoneSignedInAtAGuestsDoorGoesWhereTheApplicationSaysElseHome(): void
    {
        $places = new class implements SignedInPlaceInterface {
            /**
             * @var list<array<array-key, mixed>>
             */
            public array $asked = [];

            public function place(array $query): string|null
            {
                $this->asked[] = $query;

                return ($query['return'] ?? null) === 'sealed' ? 'https://acme.app.test/chat' : null;
            }
        };
        $sent = static fn(string $method, string $query, GuestIdentity|UserIdentity $identity): ResponseInterface => self::guestDoor(self::as($identity), $places)
            ->process(new ServerRequest($method, 'https://app.test/signin')->withQueryParams($query === '' ? [] : ['return' => $query]), self::handler());

        foreach (['GET', 'POST'] as $method) {
            self::assertSame([303, 'https://acme.app.test/chat'], [$sent($method, 'sealed', new UserIdentity('alice'))->getStatusCode(), $sent($method, 'sealed', new UserIdentity('alice'))->getHeaderLine('Location')], $method);
            self::assertSame('https://app.test/', $sent($method, 'anything else', new UserIdentity('alice'))->getHeaderLine('Location'), $method);
            self::assertSame('https://app.test/', $sent($method, '', new UserIdentity('alice'))->getHeaderLine('Location'), $method);
        }

        $places->asked = [];
        self::assertSame(204, $sent('GET', 'sealed', new GuestIdentity())->getStatusCode());
        self::assertSame([], $places->asked, 'the guest goes through, and nothing is asked');
    }

    private static function as(GuestIdentity|UserIdentity $identity): IdentityContext
    {
        $context = new IdentityContext();
        $context->setCurrent($identity);

        return $context;
    }

    private static function guestDoor(IdentityContext $context, SignedInPlaceInterface|null $places = null): RequireGuest
    {
        $router = new Router(new ArrayContainer([]), new ResponseFactory());
        $router->setBaseUrl('https://app.test');
        $router->get('/', static fn(): ResponseInterface => new Response())->name('home');

        return new RequireGuest($context, new Refusal(new Psr17Factory(), new IamConfig(), new ArrayContainer([Router::class => $router, ...($places === null ? [] : [SignedInPlaceInterface::class => $places])])));
    }

    private static function guard(IdentityContext $context, RecordingTracer|null $tracer = null): RequireSignedIn
    {
        return new RequireSignedIn($context, new Refusal(new Psr17Factory(), new IamConfig(), new ArrayContainer($tracer === null ? [] : [TracerInterface::class => $tracer])));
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
