<?php

declare(strict_types=1);

/**
 * A browser's answer to being asked for a passkey. It names nobody: who it proves is known
 * only once it stands.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication;

use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use PHPdot\Iam\Authentication\Contract\NamesNoAccountInterface;
use SensitiveParameter;

final readonly class PasskeyCredentials implements CredentialsInterface, NamesNoAccountInterface
{
    public function __construct(
        #[SensitiveParameter]
        public string $answer,
    ) {}
}
