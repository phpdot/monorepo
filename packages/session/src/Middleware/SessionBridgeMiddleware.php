<?php

declare(strict_types=1);

/**
 * Copies the session SessionMiddleware put on the request into SessionScope.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Middleware;

use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Session\SessionScope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class SessionBridgeMiddleware implements MiddlewareInterface
{
    public function __construct(
        private SessionScope $scope,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $session = $request->getAttribute(SessionMiddleware::ATTRIBUTE);

        if ($session instanceof SessionInterface) {
            $this->scope->set($session);
        }

        return $handler->handle($request);
    }
}
