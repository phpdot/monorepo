<?php

declare(strict_types=1);

/**
 * One device a person is signed in on, for a "my devices" page.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Sessions;

final readonly class DeviceEntry
{
    /**
     * @param string $deviceId
     * @param string $label The name the application gave the device when the session opened
     * @param string $agent What the browser said it is
     * @param string $signedInWith
     * @param string|null $city
     * @param string|null $country
     * @param string|null $ip
     * @param int $idle Seconds since the device was last seen
     * @param bool $current Whether it is the device asking
     */
    public function __construct(
        public string $deviceId,
        public string $label,
        public string $agent,
        public string $signedInWith,
        public string|null $city,
        public string|null $country,
        public string|null $ip,
        public int $idle,
        public bool $current,
    ) {}
}
