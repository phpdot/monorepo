<?php

declare(strict_types=1);

/**
 * The device of the current request. A browser that becomes trusted is given a fresh id, so an id planted in it earlier can never become the trusted one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Devices;

use PHPdot\Container\Attribute\Scoped;

#[Scoped(inherit: true)]
final class DeviceScope
{
    private Device|null $device = null;

    private Device|null $before = null;

    private bool $fresh = false;

    private string|null $session = null;

    private string|null $token = null;

    private bool $renew = false;

    public function set(Device $device): void
    {
        $this->device = $device;
    }

    public function current(): Device|null
    {
        return $this->device;
    }

    /**
     * Replaces the request's device id with a new one, to be sent to the browser with the
     * response.
     */
    public function freshDevice(): string
    {
        $was = $this->device;
        $id = self::uuid();

        $this->before = $was;
        $this->device = new Device($id, $was->ip ?? '', $was->agent ?? '', $was?->city, $was?->country);
        $this->fresh = true;

        return $id;
    }

    /**
     * Takes a fresh id back, when what it was made for did not happen after all.
     */
    public function keepDevice(): void
    {
        if ($this->fresh && $this->before !== null) {
            $this->device = $this->before;
        }

        $this->fresh = false;
        $this->before = null;
    }

    public function freshened(): bool
    {
        return $this->fresh;
    }

    /**
     * Names the registered session and the remember token this request acts under.
     */
    public function acting(string|null $session, string|null $token): void
    {
        $this->session = $session;
        $this->token = $token;
    }

    public function session(): string|null
    {
        return $this->session;
    }

    public function token(): string|null
    {
        return $this->token;
    }

    /**
     * Asks for this browser's remember cookie to be replaced with the response, after the
     * tokens of the others were revoked.
     */
    public function renew(): void
    {
        $this->renew = true;
    }

    public function renewing(): bool
    {
        return $this->renew;
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
