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

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Psr\Http\Message\ServerRequestInterface;
use Stringable;

final class To
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * An instant as written by ISO-8601 or a database: a date, a time to the minute or finer, an optional offset.
     */
    private const string WRITTEN_INSTANT = '/^\d{4}-\d{2}-\d{2}[T ]([01]\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d{1,9})?)?(Z|[+-](0\d|1[0-4])(:?[0-5]\d)?)?$/Di';

    /**
     * How an instant is given back: ISO-8601 in UTC with microseconds, always the same width, so two of them also
     * sort as text.
     */
    public const string INSTANT = 'Y-m-d\\TH:i:s.u\\Z';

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
     * The value as an instant, written ISO-8601 in UTC with microseconds (2026-12-15T09:00:00.000000Z), or null when
     * it is not one. It reads a DateTimeInterface, or text as ISO-8601 or a database writes it, with any offset; text
     * without an offset is UTC. A date or time that does not exist (the 30th of February, 24:00, a 60th second, an
     * offset past 14 hours) is not an instant. A date object outside the years 0000 to 9999 is written as PHP writes
     * it, wider than the rest.
     */
    public static function instant(mixed $value): string|null
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format(self::INSTANT);
        }

        $text = self::nullIfBlank($value);

        if ($text === null || preg_match(self::WRITTEN_INSTANT, $text) !== 1) {
            return null;
        }

        try {
            $read = new DateTimeImmutable(self::microseconds($text), new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();

        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $read->setTimezone(new DateTimeZone('UTC'))->format(self::INSTANT);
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

    /**
     * A request as the one array a door hands its service: the body (JSON or form), with a list's envelope folded
     * in (`filter` and `_meta` read as plain keys; `_meta.cursor` as `after`; `_meta.sort` as `sort` and `dir`),
     * and the query string last. A key the body and the query both carry keeps the body's. The service never sees
     * the request, so an API or an MCP call hands it an array of the same shape.
     *
     * @return array<mixed>
     */
    public static function flatten(ServerRequestInterface $request): array
    {
        $body = self::json($request);
        $meta = self::sorted(self::array($body['_meta'] ?? null));

        if (isset($meta['cursor'])) {
            $meta['after'] ??= $meta['cursor'];
        }

        $filter = self::array($body['filter'] ?? null);

        unset($body['_meta'], $body['filter']);

        return $filter + $meta + $body + $request->getQueryParams();
    }

    /**
     * A request's body as the array it names, whatever it was sent as: the stream's JSON first, since some servers
     * (Swoole) parse only form and multipart bodies and leave a JSON post's parsed body null; the parsed body
     * otherwise.
     *
     * @return array<mixed>
     */
    public static function json(ServerRequestInterface $request): array
    {
        $decoded = json_decode((string) $request->getBody(), true);

        return is_array($decoded) ? $decoded : self::array($request->getParsedBody());
    }

    /**
     * The `_meta.sort` envelope (`{field, dir}`, dir below zero for descending) as `sort` and `dir`; a sort with
     * no field is dropped.
     *
     * @param array<mixed> $meta The `_meta` envelope as it arrived
     *
     * @return array<mixed>
     */
    private static function sorted(array $meta): array
    {
        $sort = $meta['sort'] ?? null;

        if (!is_array($sort)) {
            return $meta;
        }

        $field = self::string($sort['field'] ?? null);

        if ($field === '') {
            unset($meta['sort']);

            return $meta;
        }

        $meta['sort'] = $field;
        $meta['dir'] = self::int($sort['dir'] ?? null, 1) < 0 ? 'desc' : 'asc';

        return $meta;
    }

    /**
     * Fractions finer than a microsecond cut to one, which is as fine as PHP keeps.
     */
    private static function microseconds(string $text): string
    {
        return (string) preg_replace('/(\.\d{6})\d+/', '$1', $text);
    }
}
