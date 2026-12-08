<?php

declare(strict_types=1);

/**
 * Finds the passwords that are only a pattern: one short piece repeated, or nothing but runs —
 * of one character, of letters or digits in order, or of keys along a keyboard row. No list
 * holds them all.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Policy;

final class WeakPattern
{
    private const int RUN = 4;

    private const int PIECE = 3;

    private const array ROWS = ['qwertyuiop', 'asdfghjkl', 'zxcvbnm', '1234567890'];

    /**
     * Whether the whole password is a piece of up to three characters repeated ("aaaaaaaaaa",
     * "abababababab"), or is made only of runs of four or more ("1234567890", "abcdefghij",
     * "qwertyuiop", "1234abcd", "qwerty123456").
     */
    public static function matches(string $password): bool
    {
        $characters = mb_str_split(mb_strtolower($password));
        $count = count($characters);

        if ($count === 0) {
            return false;
        }

        for ($piece = 1; $piece <= self::PIECE; $piece++) {
            if ($count >= $piece * 2 && self::repeats($characters, $piece)) {
                return true;
            }
        }

        $at = 0;

        while ($at < $count) {
            $run = self::runFrom($characters, $at);

            if ($run < self::RUN) {
                return false;
            }

            $at += $run;
        }

        return true;
    }

    /**
     * @param list<string> $characters
     */
    private static function repeats(array $characters, int $piece): bool
    {
        foreach ($characters as $index => $character) {
            if ($character !== $characters[$index % $piece]) {
                return false;
            }
        }

        return true;
    }

    /**
     * The length of the longest run that starts here, of any kind.
     *
     * @param list<string> $characters
     */
    private static function runFrom(array $characters, int $at): int
    {
        $longest = 1;

        foreach ([0, 1, -1] as $step) {
            $longest = max($longest, self::length($characters, $at, static fn(string $from, string $to): bool => self::steps($from, $to, $step)));
        }

        foreach ([1, -1] as $step) {
            $longest = max($longest, self::length($characters, $at, static fn(string $from, string $to): bool => self::neighbours($from, $to, $step)));
        }

        return $longest;
    }

    /**
     * @param list<string> $characters
     * @param callable(string, string): bool $follows
     */
    private static function length(array $characters, int $at, callable $follows): int
    {
        $length = 1;

        while (isset($characters[$at + $length]) && $follows($characters[$at + $length - 1], $characters[$at + $length])) {
            $length++;
        }

        return $length;
    }

    /**
     * Whether one letter or digit follows the other in order: by this step in the alphabet or
     * among the digits, or the same character when the step is zero.
     */
    private static function steps(string $from, string $to, int $step): bool
    {
        if ($step === 0) {
            return $from === $to;
        }

        if (preg_match('/^[\p{L}\p{N}]$/u', $from) !== 1 || preg_match('/^[\p{L}\p{N}]$/u', $to) !== 1) {
            return false;
        }

        return mb_ord($to) - mb_ord($from) === $step;
    }

    private static function neighbours(string $from, string $to, int $step): bool
    {
        foreach (self::ROWS as $row) {
            $place = strpos($row, $from);

            if ($place !== false && strlen($from) === 1) {
                return ($row[$place + $step] ?? null) === $to && $place + $step >= 0;
            }
        }

        return false;
    }
}
