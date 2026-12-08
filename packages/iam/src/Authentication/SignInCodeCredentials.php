<?php

declare(strict_types=1);

/**
 * The code a person was sent, answering a sign-in that waits for it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication;

use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use SensitiveParameter;

final readonly class SignInCodeCredentials implements CredentialsInterface
{
    public function __construct(
        #[SensitiveParameter]
        public string $code,
    ) {}
}
