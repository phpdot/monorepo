<?php

declare(strict_types=1);

/**
 * A request handler for tests that answers with whatever its callback returns.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Support;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class CallbackHandler implements RequestHandlerInterface
{
    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $answer
     */
    public function __construct(
        private Closure $answer,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return ($this->answer)($request);
    }
}
