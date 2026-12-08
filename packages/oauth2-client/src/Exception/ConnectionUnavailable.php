<?php

declare(strict_types=1);

/**
 * A connection cannot be used: it does not exist, the provider no longer honours it, or it was disconnected.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Exception;

final class ConnectionUnavailable extends OAuth2ClientException
{
    public function __construct(
        public readonly string $connection,
        public readonly string $state,
    ) {
        parent::__construct("Connection {$connection} cannot be used: it is {$state}.");
    }
}
