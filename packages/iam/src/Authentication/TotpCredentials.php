<?php

declare(strict_types=1);

/**
 * The six digits an authenticator app shows, answering a sign-in that waits for its second step.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication;

use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use SensitiveParameter;

final readonly class TotpCredentials implements CredentialsInterface
{
    public function __construct(
        #[SensitiveParameter]
        public string $code,
    ) {}
}
