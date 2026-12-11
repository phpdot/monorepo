<?php

declare(strict_types=1);

/**
 * What a browser says of itself, in parts: the browser, the system it runs on, and whether it
 * is held in the hand. Product names (Chrome, macOS) are never translated; the sentence a person
 * reads ("Chrome on macOS") is the application's to build, through its own translation.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Devices;

final readonly class DeviceLabels
{
    /**
     * Looked for in this order: a browser built on another names that one too (Edge says Chrome).
     */
    private const array BROWSERS = ['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari'];

    /**
     * Looked for in this order: an iPhone says "like Mac OS X", Android says Linux.
     */
    private const array SYSTEMS = ['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'macOS', 'Macintosh' => 'macOS', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux'];

    /**
     * The browser's product name; null when it is not one known here.
     */
    public static function browser(string $agent): string|null
    {
        return self::first(self::BROWSERS, $agent);
    }

    /**
     * The system's product name; null when it is not one known here.
     */
    public static function system(string $agent): string|null
    {
        return self::first(self::SYSTEMS, $agent);
    }

    /**
     * Whether the device is one held in the hand, for the picture beside it.
     */
    public static function handheld(string $agent): bool
    {
        return preg_match('/iPhone|iPad|Android|Mobile/', $agent) === 1;
    }

    /**
     * @param array<string, string> $known
     */
    private static function first(array $known, string $agent): string|null
    {
        foreach ($known as $mark => $name) {
            if (str_contains($agent, $mark)) {
                return $name;
            }
        }

        return null;
    }
}
