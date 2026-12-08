<?php

declare(strict_types=1);

/**
 * One sign-in as the registry keeps it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Sessions;

final readonly class SessionRecord
{
    /**
     * @param string $id
     * @param string $identityId
     * @param string $identityType
     * @param string $deviceId
     * @param string $tokenHash The SHA-256 of the session token; the token itself is never kept
     * @param string $signedInWith
     * @param int $lastSeenAt
     * @param int $expiresAt Slides forward with activity, never past the end
     * @param int $endsAt The absolute end of the sign-in
     * @param int|null $revokedAt
     * @param string|null $revokedReason
     */
    public function __construct(
        public string $id,
        public string $identityId,
        public string $identityType,
        public string $deviceId,
        public string $tokenHash,
        public string $signedInWith,
        public int $lastSeenAt,
        public int $expiresAt,
        public int $endsAt,
        public int|null $revokedAt = null,
        public string|null $revokedReason = null,
    ) {}

    public function alive(int $now): bool
    {
        return $this->revokedAt === null && $this->expiresAt > $now;
    }
}
