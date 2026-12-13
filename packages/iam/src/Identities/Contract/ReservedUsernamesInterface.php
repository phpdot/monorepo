<?php

declare(strict_types=1);

/**
 * The names nobody may take, kept wherever the application keeps them (a table, seeded with the words the
 * site's own addresses use). iam asks for it when someone chooses a username; the application binds it, and
 * without it no name can be chosen.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities\Contract;

interface ReservedUsernamesInterface
{
    /**
     * @param string $word The chosen name as it is read: lower-cased, its hyphens taken out (`Sign-In` arrives as `signin`)
     */
    public function reserved(string $word): bool;
}
