<?php

declare(strict_types=1);

/**
 * The browsers a person has signed in from with full proof; a sign-in from any other can be asked for more.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Devices;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Iam\Devices\Contract\KnownDeviceStoreInterface;
use Psr\Clock\ClockInterface;

#[Scoped]
final readonly class KnownDevices
{
    public function __construct(
        private KnownDeviceStoreInterface $store,
        private ClockInterface $clock,
    ) {}

    public function knows(string $identityId, string $identityType, string $deviceId): bool
    {
        return $this->store->knows($identityId, $identityType, $deviceId);
    }

    public function remember(string $identityId, string $identityType, string $deviceId): void
    {
        $this->store->remember($identityId, $identityType, $deviceId, $this->clock->now()->getTimestamp());
    }

    /**
     * After a browser was given a fresh id for one person, keeps it known for everybody else
     * who was known on the old id.
     */
    public function carry(string $from, string $to, string $butIdentityId, string $butIdentityType): void
    {
        $this->store->carry($from, $to, $butIdentityId, $butIdentityType, $this->clock->now()->getTimestamp());
    }
}
