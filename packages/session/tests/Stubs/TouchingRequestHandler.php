<?php

declare(strict_types=1);

/**
 * A request handler for tests that hands the session to a callback, then answers with a fixed status.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Stubs;

use Closure;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Session\Middleware\SessionMiddleware;
use PHPdot\Session\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class TouchingRequestHandler implements RequestHandlerInterface
{
    /**
     * @param Closure(Session): void|null $touch
     */
    public function __construct(
        private int $status = 200,
        private Closure|null $touch = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $session = $request->getAttribute(SessionMiddleware::ATTRIBUTE);

        if ($session instanceof Session && $this->touch !== null) {
            ($this->touch)($session);
        }

        return new ResponseFactory()->createResponse($this->status);
    }
}
