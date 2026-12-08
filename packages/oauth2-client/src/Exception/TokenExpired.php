<?php

declare(strict_types=1);

/**
 * A connection's access token has run out and has not been refreshed yet. Try again later; the refresher renews it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Exception;

final class TokenExpired extends OAuth2ClientException
{
    public function __construct(
        public readonly string $connection,
    ) {
        parent::__construct("The access token of connection {$connection} has expired and is waiting to be refreshed.");
    }
}
