<?php

declare(strict_types=1);

/**
 * The base of everything this package throws. Its messages never carry a password or a pepper.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Exception;

use RuntimeException;

final class PasswordException extends RuntimeException
{
    public static function invalidConfiguration(string $field, string $reason): self
    {
        return new self("Invalid password configuration '{$field}': {$reason}.");
    }

    public static function listUnreadable(): self
    {
        return new self('The list of common passwords could not be read.');
    }
}
