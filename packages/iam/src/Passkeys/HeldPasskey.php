<?php

declare(strict_types=1);

/**
 * One passkey a person holds, as they see it in a list.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Passkeys;

final readonly class HeldPasskey
{
    /**
     * @param string $id
     * @param string $name What the person calls it
     * @param int $addedAt Unix time
     * @param int|null $usedAt Unix time it last answered; null when it never did
     * @param bool $synced Whether its authenticator says it is backed up, and so may live on several devices
     */
    public function __construct(
        public string $id,
        public string $name,
        public int $addedAt,
        public int|null $usedAt,
        public bool $synced,
    ) {}
}
