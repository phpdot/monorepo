<?php

declare(strict_types=1);

/**
 * A request handler for tests that answers every request with one fixed status.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Support;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class StatusHandler implements RequestHandlerInterface
{
    public function __construct(
        private ResponseFactoryInterface $responses,
        private int $status,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->responses->createResponse($this->status);
    }
}
