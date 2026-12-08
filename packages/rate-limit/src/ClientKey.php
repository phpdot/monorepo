<?php

declare(strict_types=1);

/**
 * Turns an address into what a limit is kept by: an IPv4 address as it is, an IPv6 address by
 * its whole /64, so someone rotating addresses inside one block gains nothing.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit;

final class ClientKey
{
    public const string UNKNOWN = 'unknown';

    public static function of(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);

        if ($packed === false) {
            return self::UNKNOWN;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return strlen($packed) === 16 ? bin2hex(substr($packed, 0, 8)) . '::/64' : $ip;
    }
}
