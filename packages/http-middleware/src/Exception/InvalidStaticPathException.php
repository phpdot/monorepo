<?php

declare(strict_types=1);

/**
 * Thrown when StaticFiles is given an entry that is not a path under its root.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Exception;

final class InvalidStaticPathException extends HttpMiddlewareException
{
    public static function entry(string $path): self
    {
        return new self("'{$path}' cannot be served: an entry is a folder or a file under the root, written from '/'.");
    }
}
