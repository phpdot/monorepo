<?php

declare(strict_types=1);

/**
 * A request that needs a signed-in person came without one. The error handler answers it with 401.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Exception;

use RuntimeException;

final class NotSignedIn extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Sign in first.');
    }

    public function getStatusCode(): int
    {
        return 401;
    }

    public function getErrorCode(): string
    {
        return 'not_signed_in';
    }
}
