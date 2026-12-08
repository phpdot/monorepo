<?php

declare(strict_types=1);

/**
 * Narrowing casts for values that arrive as mixed — a request body, a query string, a database row —
 * with the default as the caller's argument. A null default keeps "absent" distinct from zero or false.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cast;

use Stringable;

final class To
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * The value as a string, trimmed, or the default when it holds nothing readable as one.
     * An array or an object that cannot be read as text is not a string: it answers the default.
     */
    public static function string(mixed $value, string $default = '', bool $trim = true): string
    {
        $result = match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof Stringable => $value->__toString(),
            default => null,
        };

        if ($result === null) {
            return $default;
        }

        return $trim ? trim($result) : $result;
    }

    /**
     * A blank string as null, for a nullable read. Blank means empty: not zero, and not the string '0'.
     */
    public static function nullIfBlank(mixed $value, bool $trim = true): string|null
    {
        $string = self::string($value, '', $trim);

        return $string === '' ? null : $string;
    }

    /**
     * The value as an integer, or the default when it is absent or would lose something as one.
     *
     * @param int|null $default Null keeps "absent" distinct from zero
     *
     * @return ($default is null ? int|null : int)
     */
    public static function int(mixed $value, int|null $default = 0): int|null
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        if (!is_string($value) || !is_numeric(trim($value))) {
            return $default;
        }

        $number = trim($value);

        return (float) (int) $number === (float) $number ? (int) $number : $default;
    }

    /**
     * The value as a float, or the default when it is absent or unreadable.
     */
    public static function float(mixed $value, float $default = 0.0): float
    {
        if (is_float($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (float) $value;
        }

        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }

        return is_string($value) && is_numeric(trim($value)) ? (float) trim($value) : $default;
    }

    /**
     * The value as a boolean, or the default when it is absent or unreadable.
     * Read as true: 1, true, yes, y, on. Read as false: 0, false, no, n, off.
     *
     * @param bool|null $default Null keeps "not asked" distinct from false
     *
     * @return ($default is null ? bool|null : bool)
     */
    public static function bool(mixed $value, bool|null $default = false): bool|null
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value !== 0.0;
        }

        if (!is_string($value)) {
            return $default;
        }

        return match (strtolower(trim($value))) {
            '1', 'true', 'yes', 'y', 'on' => true,
            '0', 'false', 'no', 'n', 'off' => false,
            default => $default,
        };
    }

    /**
     * The value when it is an array, an empty array otherwise.
     *
     * @return array<mixed>
     */
    public static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * The value when it is a lowercase UUID, as a database spells one; null for anything else.
     */
    public static function uuid(mixed $value): string|null
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1 ? $value : null;
    }

    /**
     * A query value ('?id=a,b', '?id[]=a' or 'a') as the UUIDs it names, lowercased and each once;
     * anything else is dropped.
     *
     * @return list<string>
     */
    public static function uuids(mixed $value): array
    {
        $ids = [];

        foreach (is_array($value) ? $value : [$value] as $one) {
            foreach (explode(',', self::string($one)) as $part) {
                $id = strtolower(trim($part));

                if (preg_match(self::UUID, $id) === 1) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * An identifier as storage holds it: an integer stays an integer, everything else is text.
     */
    public static function id(mixed $value): int|string
    {
        return is_int($value) ? $value : self::string($value);
    }

    /**
     * A query value ('?ids[]=3', '3,7' or 3) as the positive integers it names, each once;
     * zero and below are dropped, since no row carries them.
     *
     * @return list<int>
     */
    public static function integers(mixed $value): array
    {
        $ids = [];

        foreach (is_array($value) ? $value : [$value] as $one) {
            foreach (explode(',', self::string($one)) as $part) {
                $id = self::int($part, 0);

                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }
}
