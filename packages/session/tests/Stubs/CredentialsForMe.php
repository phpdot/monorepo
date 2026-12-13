<?php

declare(strict_types=1);

/**
 * A stub that extends a class holding a secret, with a constructor of its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Stubs;

use SensitiveParameter;

final class CredentialsForMe extends Credentials
{
    public function __construct(
        string $email,
        #[SensitiveParameter]
        string $password,
        public bool $mine,
    ) {
        parent::__construct($email, $password);
    }
}
