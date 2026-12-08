<?php

declare(strict_types=1);

/**
 * SessionBridgeMiddleware contract: a session on the request reaches the scope, anything else leaves it empty.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Unit\Middleware;

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Http\Message\ServerRequest;
use PHPdot\Session\Handler\ArrayHandler;
use PHPdot\Session\Middleware\SessionBridgeMiddleware;
use PHPdot\Session\Middleware\SessionMiddleware;
use PHPdot\Session\SessionConfig;
use PHPdot\Session\SessionManager;
use PHPdot\Session\SessionScope;
use PHPdot\Session\Tests\Stubs\StubRequestHandler;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SessionBridgeMiddlewareTest extends TestCase
{
    private SessionScope $scope;
    private SessionBridgeMiddleware $bridge;
    private StubRequestHandler $next;

    protected function setUp(): void
    {
        $this->scope = new SessionScope();
        $this->bridge = new SessionBridgeMiddleware($this->scope);
        $this->next = new StubRequestHandler(new ResponseFactory()->createResponse(204));
    }

    #[Test]
    public function copiesTheRequestSessionIntoTheScope(): void
    {
        $session = $this->manager()->start(null);
        $request = new ServerRequest('GET', '/')->withAttribute(SessionMiddleware::ATTRIBUTE, $session);

        $this->bridge->process($request, $this->next);

        self::assertSame($session, $this->scope->session());
    }

    #[Test]
    public function leavesTheScopeEmptyWhenTheRequestCarriesNoSession(): void
    {
        $this->bridge->process(new ServerRequest('GET', '/'), $this->next);

        self::assertNull($this->scope->current());
    }

    #[Test]
    public function leavesTheScopeEmptyWhenTheAttributeIsNotASession(): void
    {
        $request = new ServerRequest('GET', '/')->withAttribute(SessionMiddleware::ATTRIBUTE, 'not a session');

        $this->bridge->process($request, $this->next);

        self::assertNull($this->scope->current());
    }

    #[Test]
    public function passesTheRequestOnUnchangedAndReturnsTheHandlerResponse(): void
    {
        $request = new ServerRequest('GET', '/');

        $response = $this->bridge->process($request, $this->next);

        self::assertSame($request, $this->next->capturedRequest);
        self::assertSame(204, $response->getStatusCode());
    }

    #[Test]
    public function delegatesEvenWhenTheRequestCarriesNoSession(): void
    {
        $this->bridge->process(new ServerRequest('GET', '/'), $this->next);

        self::assertNotNull($this->next->capturedRequest);
    }

    #[Test]
    public function readsTheAttributeSessionMiddlewareWrites(): void
    {
        $upstream = new StubRequestHandler(new ResponseFactory()->createResponse(200));
        new SessionMiddleware($this->manager())->process(new ServerRequest('GET', '/'), $upstream);
        self::assertNotNull($upstream->capturedRequest);

        $this->bridge->process($upstream->capturedRequest, $this->next);

        self::assertSame(
            $upstream->capturedRequest->getAttribute(SessionMiddleware::ATTRIBUTE),
            $this->scope->session(),
        );
    }

    private function manager(): SessionManager
    {
        return new SessionManager(new ArrayHandler(), new SessionConfig(secure: false, gcProbability: 0));
    }
}
