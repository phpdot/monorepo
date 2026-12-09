<?php

declare(strict_types=1);

/**
 * Code ran before its entry point said who is running it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Exception;

final class NoIdentityException extends IamException
{
    public static function unset(): self
    {
        return new self('No identity is set: every entry point sets one before any application code runs.');
    }
}
