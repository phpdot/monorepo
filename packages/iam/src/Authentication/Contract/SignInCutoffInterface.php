<?php

declare(strict_types=1);

/**
 * A mark in time for an identity: every sign-in begun before it is void. It is made when
 * what a waiting sign-in already proved may no longer be true, such as a changed password or
 * "sign out everywhere".
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication\Contract;

interface SignInCutoffInterface
{
    /**
     * Voids every sign-in of the identity that has begun and not finished.
     */
    public function mark(string $identityId, string $identityType): void;

    /**
     * Whether a sign-in begun at this moment is void.
     *
     * @param float $began Epoch seconds, with the fraction
     */
    public function before(string $identityId, string $identityType, float $began): bool;
}
