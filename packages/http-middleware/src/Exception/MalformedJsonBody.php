<?php

declare(strict_types=1);

/**
 * Thrown when a request says its body is JSON and the body cannot be read as JSON.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Exception;

final class MalformedJsonBody extends HttpMiddlewareException
{
    public const string CODE = 'malformed_json_body';

    public function __construct()
    {
        parent::__construct('The request body is not valid JSON.');
    }

    public function getStatusCode(): int
    {
        return 400;
    }

    public function getErrorCode(): string
    {
        return self::CODE;
    }
}
