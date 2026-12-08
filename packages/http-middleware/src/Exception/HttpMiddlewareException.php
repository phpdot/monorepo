<?php

declare(strict_types=1);

/**
 * Base exception for all http-middleware exceptions.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Exception;

use RuntimeException;

class HttpMiddlewareException extends RuntimeException {}
