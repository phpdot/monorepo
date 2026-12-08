<?php

declare(strict_types=1);

/**
 * A token was not accepted. The reason is for the log; the token itself is never in it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\Exception;

use Throwable;

final class InvalidTokenException extends JwtException
{
    public function __construct(
        public readonly string $reason,
        Throwable|null $previous = null,
    ) {
        parent::__construct("The token was not accepted: {$reason}.", 0, $previous);
    }
}
