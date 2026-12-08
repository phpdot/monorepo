<?php

declare(strict_types=1);

/**
 * One backup code, however it is typed, answering a sign-in that waits for its second step.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication;

use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use SensitiveParameter;

final readonly class BackupCodeCredentials implements CredentialsInterface
{
    public function __construct(
        #[SensitiveParameter]
        public string $code,
    ) {}
}
