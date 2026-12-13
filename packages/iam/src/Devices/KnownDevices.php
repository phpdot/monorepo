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
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Contract\KnownDeviceStoreInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

#[Scoped]
final readonly class KnownDevices
{
    public function __construct(
        private KnownDeviceStoreInterface $store,
        private IamConfig $config,
        private ClockInterface $clock = new NativeClock(),
    ) {}

    /**
     * Whether the device is known for the identity: not forgotten, and used within the last knownDeviceDays. It is
     * judged when asked, so nothing has to run for an unused device to be asked again.
     */
    public function knows(string $identityId, string $identityType, string $deviceId): bool
    {
        return $this->store->knows($identityId, $identityType, $deviceId, $this->clock->now()->getTimestamp() - $this->config->knownDeviceDays * 86400);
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
