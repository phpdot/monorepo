<?php

declare(strict_types=1);

/**
 * Whether an account still stands: not disabled, locked or deleted since it signed in. The application answers it
 * from its own people; iam asks it, beside the session's own standing, each time a signed-in identity is revalidated.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication\Contract;

use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;

interface AccountStandingInterface
{
    public function stands(IdentityInterface $identity): bool;
}
