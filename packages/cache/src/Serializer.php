<?php

declare(strict_types=1);

/**
 * Turns a cached value into JSON and back, so only plain data, never an object, can come out of a store.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache;

use JsonException;

final class Serializer
{
    private const int DEPTH = 64;

    /**
     * Encode a value as JSON. An object is stored as the plain data it exposes.
     * The encoder is given one level less than the decoder, which counts the innermost value as a level.
     *
     * @param mixed $value The value to encode.
     *
     * @return string|null Null when the value cannot be encoded.
     */
    public function serialize(mixed $value): string|null
    {
        try {
            return \json_encode(
                $value,
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION,
                self::DEPTH - 1,
            );
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * Decode JSON back to plain data: scalars, null and arrays.
     *
     * @param string $data The stored JSON.
     *
     * @return mixed Null when the data is not JSON this serializer could have written.
     */
    public function unserialize(string $data): mixed
    {
        try {
            return \json_decode($data, true, self::DEPTH, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }
}
