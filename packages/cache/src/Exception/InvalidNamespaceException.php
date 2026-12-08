<?php

declare(strict_types=1);

/**
 * Thrown when a driver is given no namespace of its own, so clearing it would reach data that is not its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache\Exception;

final class InvalidNamespaceException extends CacheException
{
    /**
     * @return self
     */
    public static function emptyPrefix(): self
    {
        return new self('The cache needs a prefix of its own: clearing it would otherwise reach every key.');
    }

    /**
     * @return self
     */
    public static function emptyDirectory(): self
    {
        return new self('The cache needs a directory of its own: clearing it would otherwise reach every file.');
    }
}
