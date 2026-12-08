<?php

declare(strict_types=1);

/**
 * More names nobody may take, kept wherever the application keeps them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Identities\Contract;

interface ReservedUsernamesInterface
{
    public function reserved(string $name): bool;
}
