<?php

declare(strict_types=1);

/**
 * Reads a database row's columns as the types the store expects, whatever the driver returned them as.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Store;

final readonly class Columns
{
    /**
     * @param array<mixed> $row
     * @param string $key
     *
     * @return string
     */
    public static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    /**
     * @param array<mixed> $row
     * @param string $key
     *
     * @return string|null
     */
    public static function nullableString(array $row, string $key): string|null
    {
        return ($row[$key] ?? null) === null ? null : self::string($row, $key);
    }

    /**
     * @param array<mixed> $row
     * @param string $key
     *
     * @return int
     */
    public static function int(array $row, string $key): int
    {
        $value = $row[$key] ?? null;

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }
}
