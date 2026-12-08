<?php

declare(strict_types=1);

/**
 * The base of everything this package throws.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Exception;

use RuntimeException;

class RateLimitException extends RuntimeException
{
    public static function storeFailed(): self
    {
        return new self('The rate limiter could not count in its store.');
    }

    public static function invalidConfiguration(string $field, string $reason): self
    {
        return new self("Invalid rate-limit configuration '{$field}': {$reason}.");
    }
}
