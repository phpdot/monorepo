<?php

declare(strict_types=1);

/**
 * A PSR-15 middleware test double: stamps its own tag on the response and counts the requests it served.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class TaggingMiddleware implements MiddlewareInterface
{
    public int $served = 0;

    public function __construct(
        private readonly string $tag,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->served++;

        return $handler->handle($request)->withHeader('X-Tag', $this->tag);
    }
}
