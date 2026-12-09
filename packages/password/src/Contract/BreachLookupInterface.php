<?php

declare(strict_types=1);

/**
 * Says whether a password is known from a breach.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Contract;

use SensitiveParameter;

interface BreachLookupInterface
{
    /**
     * True when the password is known from a breach, false when it is not, null when the lookup
     * could not answer.
     */
    public function breached(#[SensitiveParameter] string $password): bool|null;
}
