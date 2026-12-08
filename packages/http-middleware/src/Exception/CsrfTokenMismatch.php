<?php

declare(strict_types=1);

/**
 * Thrown when a request that changes something does not carry the session's CSRF token.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Exception;

final class CsrfTokenMismatch extends HttpMiddlewareException
{
    public const string CODE = 'csrf_token_mismatch';

    public function __construct()
    {
        parent::__construct('The request does not carry the CSRF token of its session.');
    }

    public function getStatusCode(): int
    {
        return 403;
    }

    public function getErrorCode(): string
    {
        return self::CODE;
    }
}
