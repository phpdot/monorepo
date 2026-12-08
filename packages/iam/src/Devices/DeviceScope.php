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

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
