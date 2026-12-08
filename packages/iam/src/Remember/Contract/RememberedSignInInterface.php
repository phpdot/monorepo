<?php

declare(strict_types=1);

/**
 * The sign-in as the remember-me middleware needs it: who is signed in on this request, and letting a remembered person back in. The sign-in flow implements it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Remember\Contract;

use PHPdot\Iam\Remember\Redemption;

interface RememberedSignInInterface
{
    /**
     * The registered session this request is signed in under; null when nobody is signed in.
     */
    public function current(): string|null;

    /**
     * Signs the remembered person in on this request, when they are still admitted.
     *
     * @return string|null The newly registered session's id; null when the person is refused
     */
    public function enter(Redemption $remembered): string|null;
}
