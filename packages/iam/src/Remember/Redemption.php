<?php

declare(strict_types=1);

/**
 * What a remember cookie stood for when it was presented.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Remember;

final readonly class Redemption
{
    /**
     * @param string $tokenId
     * @param string $identityId
     * @param string $identityType
     * @param string $deviceId
     * @param bool $copied Whether the cookie came back long after it was spent: somebody holds a copy
     * @param bool $repeat Whether it had been spent already, copy or not
     * @param int $expiresAt When the token ends; a sign-in it renews ends no later
     */
    public function __construct(
        public string $tokenId,
        public string $identityId,
        public string $identityType,
        public string $deviceId,
        public bool $copied = false,
        public bool $repeat = false,
        public int $expiresAt = 0,
    ) {}
}
