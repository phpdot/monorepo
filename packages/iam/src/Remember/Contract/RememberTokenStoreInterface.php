<?php

declare(strict_types=1);

/**
 * Where remember tokens are kept: an id and the hash of a secret, spent on use. The secret itself is never stored.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Remember\Contract;

use PHPdot\Iam\Remember\Redemption;
use SensitiveParameter;

interface RememberTokenStoreInterface
{
    /**
     * @return string The new token's id
     */
    public function add(string $identityId, string $identityType, string $deviceId, #[SensitiveParameter] string $secretHash, int $expiresAt, int $now): string;

    /**
     * Spends the token, once, however many requests present it at the same moment.
     *
     * A token spent within the grace is a repeat — two tabs racing — and stands. One spent
     * longer ago is a copy: it is reported once, killed, and stands for nobody afterwards.
     * A revoked token stands for nobody unless it is a copy still to be reported; one that was
     * revoked before it was ever spent is not spent now, and never becomes a copy.
     */
    public function redeem(string $tokenId, #[SensitiveParameter] string $secretHash, int $now, int $grace): Redemption|null;

    /**
     * What the token stands for while it lives, without spending it.
     */
    public function living(string $tokenId, #[SensitiveParameter] string $secretHash, int $now, int $grace): Redemption|null;

    /**
     * Whether the token was not revoked and has not run out, spent or not.
     */
    public function stands(string $tokenId, int $now): bool;

    /**
     * Revokes the identity's tokens: those of one device, or all when none is named, sparing
     * the one token named.
     *
     * @return int How many were revoked
     */
    public function revoke(string $identityId, string $identityType, string|null $deviceId, string|null $butToken, int $now): int;

    /**
     * The devices that hold a token of this identity that was never spent and still lives.
     *
     * @return list<string>
     */
    public function remembered(string $identityId, string $identityType, int $now): array;
}
