<?php

declare(strict_types=1);

/**
 * Settings of the HTTP edge of identity.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Config;

use PHPdot\Container\Attribute\Config;

#[Config('iam')]
final readonly class IamConfig
{
    /**
     * @param string $signInRoute The name of the route a person who is not signed in is sent to
     */
    public function __construct(
        public string $signInRoute = 'auth.signin',
    ) {}
}
