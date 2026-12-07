<?php

declare(strict_types=1);

/**
 * Resolves a middleware from the container inside each request, never when the pipeline is built.
 *
 * A pipeline is built once per worker, so a request-scoped middleware held directly would be shared by every request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use PHPdot\HttpMiddleware\Exception\InvalidMiddlewareException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class LazyMiddleware implements MiddlewareInterface
{
    /**
     * @param class-string<MiddlewareInterface> $middleware
     */
    public function __construct(
        private ContainerInterface $container,
        private string $middleware,
    ) {}

    /**
     * @throws InvalidMiddlewareException When the container resolves the id to something that is not a middleware.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $resolved = $this->container->get($this->middleware);

        if (!$resolved instanceof MiddlewareInterface) {
            throw InvalidMiddlewareException::resolvedFrom($this->middleware);
        }

        return $resolved->process($request, $handler);
    }
}
