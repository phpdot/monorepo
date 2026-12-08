<?php

declare(strict_types=1);

/**
 * Thrown when a Content-Security-Policy source would break out of its directive.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Exception;

final class InvalidCspSourceException extends HttpMiddlewareException
{
    public static function source(string $source): self
    {
        return new self("'{$source}' cannot be a Content-Security-Policy source: it is empty or holds a space, ';' or ','.");
    }

    public static function nonceWithoutContainer(): self
    {
        return new self('A Content-Security-Policy nonce needs the container: pass it to SecurityHeaders.');
    }
}
