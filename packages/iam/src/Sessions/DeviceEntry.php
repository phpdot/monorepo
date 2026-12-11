<?php

declare(strict_types=1);

/**
 * One device a person is signed in on, for a "my devices" page.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Sessions;

use PHPdot\Iam\Devices\DeviceLabels;

final readonly class DeviceEntry
{
    /**
     * The browser's product name, read from the agent; null when it is not one known.
     */
    public string|null $browser;

    /**
     * The system's product name, read from the agent; null when it is not one known.
     */
    public string|null $system;

    /**
     * Whether the device is held in the hand, read from the agent.
     */
    public bool $handheld;

    /**
     * The browser, the system and whether it is handheld are read from the agent here, never
     * stored: the application words them ("Chrome on macOS") through its own translation.
     *
     * @param string $deviceId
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
        public string $agent,
        public string $signedInWith,
        public string|null $city,
        public string|null $country,
        public string|null $ip,
        public int $idle,
        public bool $current,
    ) {
        $this->browser = DeviceLabels::browser($agent);
        $this->system = DeviceLabels::system($agent);
        $this->handheld = DeviceLabels::handheld($agent);
    }
}
