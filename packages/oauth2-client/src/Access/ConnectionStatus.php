<?php

declare(strict_types=1);

/**
 * Whether a connection can be used.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Access;

enum ConnectionStatus: string
{
    case Active = 'active';
    case Broken = 'broken';
    case Revoked = 'revoked';
}
