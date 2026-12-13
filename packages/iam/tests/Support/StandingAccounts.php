<?php

declare(strict_types=1);

/**
 * Every account stands: a test whose subject is the session's own standing.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use PHPdot\Iam\Authentication\Contract\AccountStandingInterface;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;

final class StandingAccounts implements AccountStandingInterface
{
    public function stands(IdentityInterface $identity): bool
    {
        return true;
    }
}
