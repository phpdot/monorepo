<?php

declare(strict_types=1);

/**
 * A stub whose secret is marked by the constructor of the class it extends.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Stubs;

use SensitiveParameter;

class Credentials
{
    public function __construct(
        public string $email,
        #[SensitiveParameter]
        public string $password,
    ) {}
}
