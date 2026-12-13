<?php

declare(strict_types=1);

/**
 * The application's configuration, read only: what a package's definitions provider reads its choices from.
 *
 * A key is dot notation: the file's name, then the path inside it (`database.default`).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Config;

interface ConfigurationInterface
{
    /**
     * The value under a key, or the default when the key is absent.
     *
     * @param string $key
     * @param mixed $default
     *
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * The string under a key; the default when it is absent or not a string.
     *
     * @param string $key
     * @param string $default
     *
     * @return string
     */
    public function string(string $key, string $default = ''): string;

    /**
     * The integer under a key; the default when it is absent or not an integer.
     *
     * @param string $key
     * @param int $default
     *
     * @return int
     */
    public function integer(string $key, int $default = 0): int;

    /**
     * The boolean under a key; the default when it is absent or not a boolean.
     *
     * @param string $key
     * @param bool $default
     *
     * @return bool
     */
    public function boolean(string $key, bool $default = false): bool;

    /**
     * The array under a key; the default when it is absent or not an array.
     *
     * @param string $key
     * @param array<mixed> $default
     *
     * @return array<mixed>
     */
    public function array(string $key, array $default = []): array;

    /**
     * Whether a key is present, even holding null.
     *
     * @param string $key
     *
     * @return bool
     */
    public function has(string $key): bool;

    /**
     * Every value of one file (or nested section), empty when there is none.
     *
     * @param string $section
     *
     * @return array<string, mixed>
     */
    public function section(string $section): array;

    /**
     * A section as the typed object its package declares for it.
     *
     * @template T of object
     *
     * @param string $section
     * @param class-string<T> $class
     *
     * @throws \Throwable When the section cannot fill the class
     *
     * @return T
     */
    public function dto(string $section, string $class): object;

    /**
     * The environment the application runs in (`development`, `production`, ...).
     *
     * @return string
     */
    public function environment(): string;
}
