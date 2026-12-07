<?php

declare(strict_types=1);

/**
 * Raised when the container resolves a middleware id to something that is not a PSR-15 middleware.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Exception;

final class InvalidMiddlewareException extends HttpMiddlewareException
{
    public static function resolvedFrom(string $middleware): self
    {
        return new self("The container resolved '{$middleware}' to something else.");
    }
}
