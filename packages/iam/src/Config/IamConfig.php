<?php

declare(strict_types=1);

/**
 * Settings of the HTTP edge of identity and of usernames.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Config;

use InvalidArgumentException;
use PHPdot\Container\Attribute\Config;

#[Config('iam')]
final readonly class IamConfig
{
    /**
     * @var list<string>
     */
    public array $reservedUsernames;

    /**
     * @param string $signInRoute The name of the route a person who is not signed in is sent to
     * @param int $usernameShortest The fewest characters a username may have
     * @param int $usernameLongest The most characters a username may have
     * @param string $usernamePrefix What every generated username starts with; a name that starts with it is nobody's to choose
     * @param int $usernameRandomLength How many random characters follow the prefix
     * @param array<array-key, mixed> $reservedUsernames Names nobody may take, such as the words the site's own addresses use; hyphens are ignored when comparing
     *
     * @throws InvalidArgumentException When a value cannot be used
     */
    public function __construct(
        public string $signInRoute = 'auth.signin',
        public int $usernameShortest = 3,
        public int $usernameLongest = 39,
        public string $usernamePrefix = 'u-',
        public int $usernameRandomLength = 8,
        array $reservedUsernames = [],
    ) {
        if ($usernameShortest < 2 || $usernameLongest < $usernameShortest) {
            throw new InvalidArgumentException('iam: a username is at least 2 characters, and the longest is not shorter than the shortest.');
        }

        if (preg_match('/^[a-z0-9][a-z0-9-]*$/D', $usernamePrefix) !== 1 || $usernameRandomLength < 4) {
            throw new InvalidArgumentException('iam: the username prefix is lower-case letters, digits and hyphens, and at least 4 random characters follow it.');
        }

        $generated = strlen($usernamePrefix) + $usernameRandomLength;

        if ($generated < $usernameShortest || $generated > $usernameLongest) {
            throw new InvalidArgumentException('iam: a generated username must itself be of an allowed length.');
        }

        $words = [];

        foreach ($reservedUsernames as $word) {
            if (!is_string($word) || $word === '') {
                throw new InvalidArgumentException('iam: each reserved username is a non-empty word.');
            }

            $words[] = $word;
        }

        $this->reservedUsernames = $words;
    }
}
