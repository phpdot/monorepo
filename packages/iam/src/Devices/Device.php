<?php

declare(strict_types=1);

/**
 * The browser a request came from, and where from.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Devices;

final readonly class Device
{
    /**
     * @param string $id The id in the browser's signed device cookie
     * @param string $ip
     * @param string $agent What the browser says it is
     * @param string|null $city
     * @param string|null $country Two upper-case letters
     */
    public function __construct(
        public string $id,
        public string $ip = '',
        public string $agent = '',
        public string|null $city = null,
        public string|null $country = null,
    ) {}
}
