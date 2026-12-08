<?php

declare(strict_types=1);

/**
 * A request handler for tests that answers with a fixed status and headers.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Support;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class HeaderedHandler implements RequestHandlerInterface
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private ResponseFactoryInterface $responses,
        private int $status = 200,
        private array $headers = [],
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->responses->createResponse($this->status);

        foreach ($this->headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }
}
