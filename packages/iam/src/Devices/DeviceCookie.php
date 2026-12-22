<?php

declare(strict_types=1);

/**
 * The device cookie: the device id and a signature, so a browser cannot take an id it has only seen.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Devices;

use PHPdot\Contracts\Crypt\SignerInterface;
use PHPdot\Iam\Config\IamConfig;

final class DeviceCookie
{
    public const string PURPOSE = 'device';

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public static function value(SignerInterface $signer, string $device): string
    {
        return $device . '.' . rtrim(strtr(base64_encode($signer->mac($device, self::PURPOSE)), '+/', '-_'), '=');
    }

    /**
     * The device id, when the value is one this application signed; null otherwise.
     */
    public static function read(SignerInterface $signer, string $value): string|null
    {
        $parts = explode('.', $value, 2);
        $device = $parts[0];
        $signature = $parts[1] ?? '';
        $mac = preg_match('/^[A-Za-z0-9_-]{43}$/D', $signature) === 1 ? base64_decode(strtr($signature, '-_', '+/'), true) : false;

        return preg_match(self::UUID, $device) === 1 && is_string($mac) && $signer->verifies($mac, $device, self::PURPOSE) ? $device : null;
    }

    /**
     * The Set-Cookie header that gives the browser this device id: kept for the configured
     * days, on the configured domain, sent only over https, hidden from scripts.
     */
    public static function header(SignerInterface $signer, IamConfig $config, string $device): string
    {
        return sprintf(
            '%s=%s; Max-Age=%d; %s; Secure; HttpOnly; SameSite=Lax',
            $config->deviceCookie,
            self::value($signer, $device),
            $config->deviceCookieDays * 86400,
            $config->cookieScope(),
        );
    }
}
