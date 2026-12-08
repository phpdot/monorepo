<?php

declare(strict_types=1);

/**
 * A remember cookie came back long after it was spent: somebody holds a copy. The device was signed out.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Remember\Event;

final readonly class RememberTokenReused
{
    public function __construct(
        public string $identityId,
        public string $identityType,
        public string $deviceId,
    ) {}
}
