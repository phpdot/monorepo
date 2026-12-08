<?php

declare(strict_types=1);

/**
 * How passwords are hashed and which ones are accepted.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Config;

use PHPdot\Container\Attribute\Config;
use PHPdot\Password\Exception\PasswordException;
use SensitiveParameter;

#[Config('password')]
final readonly class PasswordConfig
{
    /**
     * @var array<int, string>
     */
    public array $olderPeppers;

    /**
     * @var list<string>
     */
    public array $siteWords;

    /**
     * @param string $pepper A secret kept outside the database, mixed into every hash; none when empty
     * @param int $pepperId The current pepper's id, written inside each hash; raise it with every new pepper
     * @param array<array-key, mixed>|string $olderPeppers Older peppers by id, or the same as text: "1:pepper,2:pepper"
     * @param int $memoryCost Argon2id memory, in KiB
     * @param int $timeCost Argon2id passes
     * @param int $threads Argon2id threads
     * @param int $minLength The fewest characters a password may have
     * @param int $maxBytes The most bytes a password may have
     * @param array<array-key, mixed> $siteWords Words of the site itself, which no password may be built on
     * @param bool $bareHashesKeyed What a stored hash that names no pepper is: false, made without a pepper; true, made with pepper 1 before ids were written
     * @param string $breachUrl Where HttpRangeSource asks for a range of breached-password hashes, by k-anonymity; nothing is asked when empty
     * @param string $breachUserAgent How HttpRangeSource names the application to that service; nothing is sent when empty
     *
     * @throws PasswordException When a value cannot be used
     */
    public function __construct(
        #[SensitiveParameter]
        public string $pepper = '',
        public int $pepperId = 1,
        #[SensitiveParameter]
        array|string $olderPeppers = [],
        public int $memoryCost = 65536,
        public int $timeCost = 4,
        public int $threads = 1,
        public int $minLength = 10,
        public int $maxBytes = 1024,
        array $siteWords = [],
        public bool $bareHashesKeyed = false,
        public string $breachUrl = '',
        public string $breachUserAgent = '',
    ) {
        if ($breachUrl !== '' && (!str_starts_with($breachUrl, 'https://') || filter_var($breachUrl, FILTER_VALIDATE_URL) === false || str_contains($breachUrl, '?') || str_contains($breachUrl, '#'))) {
            throw PasswordException::invalidConfiguration('breachUrl', 'it is an https address without a query, to which the five-character prefix is appended');
        }

        if (preg_match('/^[\x21-\x7E][\x20-\x7E]{0,199}$/D', $breachUserAgent) !== 1 && $breachUserAgent !== '') {
            throw PasswordException::invalidConfiguration('breachUserAgent', 'it is a short line of plain characters');
        }

        if ($pepperId < 1 || $pepperId > 99999) {
            throw PasswordException::invalidConfiguration('pepperId', 'it is a number from 1 to 99999');
        }

        $peppers = [];

        foreach (is_string($olderPeppers) ? self::parse($olderPeppers) : $olderPeppers as $id => $one) {
            if (!is_int($id) || $id < 1 || $id > 99999 || !is_string($one) || $one === '') {
                throw PasswordException::invalidConfiguration('olderPeppers', 'each is a non-empty pepper under its id, a number from 1 to 99999');
            }

            if ($pepper !== '' && $id === $pepperId) {
                throw PasswordException::invalidConfiguration('olderPeppers', "an older pepper carries the current pepper's id");
            }

            $peppers[$id] = $one;
        }

        if ($memoryCost < 8 || $timeCost < 1 || $threads < 1) {
            throw PasswordException::invalidConfiguration('memoryCost, timeCost, threads', 'each is a positive number, and the memory at least 8');
        }

        if ($minLength < 1 || $maxBytes < $minLength * 4) {
            throw PasswordException::invalidConfiguration('minLength, maxBytes', 'the length is at least 1 and the byte ceiling at least four times it, so the shortest password fits in any script');
        }

        $words = [];

        foreach ($siteWords as $word) {
            if (!is_string($word) || $word === '') {
                throw PasswordException::invalidConfiguration('siteWords', 'each is a non-empty word');
            }

            $words[] = $word;
        }

        $this->olderPeppers = $peppers;
        $this->siteWords = $words;
    }

    /**
     * @return array<int, string>
     */
    private static function parse(#[SensitiveParameter] string $older): array
    {
        $peppers = [];

        foreach (explode(',', $older) as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            if (preg_match('/^([1-9][0-9]{0,4}):(.+)$/sD', $entry, $parts) !== 1 || isset($peppers[(int) $parts[1]])) {
                throw PasswordException::invalidConfiguration('olderPeppers', 'as text each is written id:pepper, separated by commas');
            }

            $peppers[(int) $parts[1]] = $parts[2];
        }

        return $peppers;
    }
}
