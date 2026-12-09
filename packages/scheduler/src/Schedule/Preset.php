<?php

declare(strict_types=1);

/**
 * Named timings the interface offers — a menu over pattern strings, not a
 * second source of truth: a preset expands to its expression at define time
 * and the schedule owns the resulting string forever.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Schedule;

enum Preset: string
{
    case EVERY_MINUTE = 'every-minute';
    case EVERY_FIVE_MINUTES = 'every-5-minutes';
    case HOURLY = 'hourly';
    case DAILY_MIDNIGHT = 'daily-midnight';

    /**
     * @param string $scheduleId The seed spreading staggered presets
     *
     * @return string The pattern expression this preset expands to.
     */
    public function expression(string $scheduleId): string
    {
        return match ($this) {
            self::EVERY_MINUTE => '60s',
            self::EVERY_FIVE_MINUTES => '300s',
            self::HOURLY => '0 * * * *',
            self::DAILY_MIDNIGHT => sprintf('%d 0 * * *', crc32($scheduleId) % 60),
        };
    }

    /**
     * @return string The names a user may pass, comma-separated.
     */
    public static function names(): string
    {
        return implode(', ', array_map(static fn(self $case): string => $case->value, self::cases()));
    }
}
