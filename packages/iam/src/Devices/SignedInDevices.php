<?php

declare(strict_types=1);

/**
 * A person's devices as one thing: listed, signed out one at a time, or all but this one. Signing a device out ends its sessions, revokes its remember tokens and forgets it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Devices;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Iam\Authentication\Contract\SignInCutoffInterface;
use PHPdot\Iam\Devices\Contract\KnownDeviceStoreInterface;
use PHPdot\Iam\Remember\Contract\RememberTokenStoreInterface;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use PHPdot\Iam\Sessions\DeviceEntry;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

#[Scoped]
final readonly class SignedInDevices
{
    public function __construct(
        private SessionRegistryInterface $sessions,
        private RememberTokenStoreInterface $tokens,
        private KnownDeviceStoreInterface $known,
        private SignInCutoffInterface $cutoff,
        private ClockInterface $clock = new NativeClock(),
    ) {}

    /**
     * @return list<DeviceEntry>
     */
    public function list(string $identityId, string $identityType, string $thisDevice): array
    {
        return $this->sessions->devices($identityId, $identityType, $thisDevice, $this->tokens->remembered($identityId, $identityType, $this->now()));
    }

    /**
     * The tokens go first, so nothing can sign the device back in while its sessions end.
     *
     * @return list<string> The ids of the sessions that were ended, for closing what hangs on them
     */
    public function signOut(string $identityId, string $identityType, string $deviceId, string $reason): array
    {
        $now = $this->now();

        $this->tokens->revoke($identityId, $identityType, $deviceId, null, $now);
        $this->known->forget($identityId, $identityType, $deviceId, $now);

        return $this->sessions->endDevice($identityId, $identityType, $deviceId, $reason);
    }

    /**
     * Signs the identity out on this device as the person does it themselves: its sessions and remember tokens end,
     * and the device stays known, so the next sign-in here asks for no code. The tokens go first.
     *
     * @return list<string> The ids of the sessions that were ended
     */
    public function leave(string $identityId, string $identityType, string $deviceId, string $reason): array
    {
        $this->tokens->revoke($identityId, $identityType, $deviceId, null, $this->now());

        return $this->sessions->endDevice($identityId, $identityType, $deviceId, $reason);
    }

    /**
     * Signs every device out but the session, its device and the remember token named, and
     * voids every sign-in of the identity still waiting for a step.
     *
     * @return list<string> The ids of the sessions that were ended
     */
    public function signOutAll(string $identityId, string $identityType, string|null $butSession, string|null $butToken, string $reason): array
    {
        $now = $this->now();
        $kept = $butSession === null ? null : $this->sessions->find($butSession);

        $this->cutoff->mark($identityId, $identityType);
        $this->tokens->revoke($identityId, $identityType, null, $butToken, $now);
        $this->known->forgetAll($identityId, $identityType, $kept?->deviceId, $now);

        return $this->sessions->endAll($identityId, $identityType, $butSession, $reason);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
