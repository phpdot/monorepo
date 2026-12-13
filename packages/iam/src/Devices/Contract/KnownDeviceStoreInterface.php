<?php

declare(strict_types=1);

/**
 * The browsers a person has signed in from with full proof.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Devices\Contract;

interface KnownDeviceStoreInterface
{
    /**
     * Whether the device is known for the identity: not forgotten, and used at or after the moment given.
     */
    public function knows(string $identityId, string $identityType, string $deviceId, int $usedSince): bool;

    /**
     * Keeps the device known, or known again, and stamps it used now.
     */
    public function remember(string $identityId, string $identityType, string $deviceId, int $now): void;

    /**
     * A browser was given a fresh id: everybody else who is known on the old id becomes known
     * on the new one too, linked to the old, as recently used as they were there.
     */
    public function carry(string $from, string $to, string $butIdentityId, string $butIdentityType, int $now): void;

    /**
     * Forgets a device and every id it was carried from or to — the whole chain is one browser.
     */
    public function forget(string $identityId, string $identityType, string $deviceId, int $now): void;

    /**
     * Forgets every device of the identity but the one named.
     */
    public function forgetAll(string $identityId, string $identityType, string|null $butDevice, int $now): void;
}
