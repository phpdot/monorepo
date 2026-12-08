<?php

declare(strict_types=1);

/**
 * The passwords too common to accept: the published list of the hundred thousand most used,
 * lower-cased, shipped whole as a data file. Entries shorter than the shortest accepted
 * password are left out when it is read, once per process for each length.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Policy;

use PHPdot\Password\Exception\PasswordException;
use SensitiveParameter;

final class CommonPasswords
{
    public const string FILE = __DIR__ . '/../../resources/common-passwords.txt';

    /**
     * @var array<int, array<string, true>>
     */
    private static array $listed = [];

    /**
     * @throws PasswordException When the list cannot be read
     */
    public static function has(#[SensitiveParameter] string $password, int $minLength): bool
    {
        return isset(self::from($minLength)[mb_strtolower($password)]);
    }

    /**
     * @throws PasswordException When the list cannot be read
     */
    public static function count(int $minLength): int
    {
        return count(self::from($minLength));
    }

    /**
     * @return array<string, true>
     */
    private static function from(int $minLength): array
    {
        if (isset(self::$listed[$minLength])) {
            return self::$listed[$minLength];
        }

        $lines = is_file(self::FILE) ? file(self::FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;

        if ($lines === false || $lines === []) {
            throw PasswordException::listUnreadable();
        }

        $listed = [];

        foreach ($lines as $line) {
            if (mb_strlen($line) >= $minLength) {
                $listed[$line] = true;
            }
        }

        return self::$listed[$minLength] = $listed;
    }
}
