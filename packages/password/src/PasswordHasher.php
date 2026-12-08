<?php

declare(strict_types=1);

/**
 * Hashes passwords with Argon2id, named explicitly so the algorithm never changes with a PHP
 * version. With a pepper, the password is first keyed with a secret kept outside the database,
 * so a stolen table alone cannot be guessed against; the pepper's id is written in the hash
 * ("p2:…"), so after a rotation the old pepper still verifies and the hash asks to be made
 * again.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Security\PasswordHasherInterface;
use PHPdot\Password\Config\PasswordConfig;
use SensitiveParameter;

#[Singleton]
#[Binds(PasswordHasherInterface::class)]
final readonly class PasswordHasher implements PasswordHasherInterface
{
    private const string NO_PEPPER = 'phpdot/password: a hash whose pepper is unknown';

    /**
     * @var array<int, string>
     */
    private array $peppers;

    /**
     * @var array{memory_cost: int, time_cost: int, threads: int}
     */
    private array $cost;

    public function __construct(
        private PasswordConfig $config,
    ) {
        $this->peppers = ($config->pepper === '' ? [] : [$config->pepperId => $config->pepper]) + $config->olderPeppers;
        $this->cost = ['memory_cost' => $config->memoryCost, 'time_cost' => $config->timeCost, 'threads' => $config->threads];
    }

    public function hash(#[SensitiveParameter] string $plain): string
    {
        if ($this->config->pepper === '') {
            return password_hash($plain, PASSWORD_ARGON2ID, $this->cost);
        }

        return 'p' . $this->config->pepperId . ':' . password_hash(self::keyed($plain, $this->config->pepper), PASSWORD_ARGON2ID, $this->cost);
    }

    /**
     * A hash that names a pepper is verified with that pepper, current or older. A hash that
     * names none was made without a pepper, or with pepper 1 before ids were written: both are
     * tried. A hash whose pepper is gone still costs a whole verification, so no account is
     * told apart by time.
     */
    public function verify(#[SensitiveParameter] string $plain, string $hash): bool
    {
        [$id, $argon] = self::split($hash);

        if ($id === null) {
            $first = $this->peppers[1] ?? null;
            $bare = password_verify($plain, $hash);
            $keyed = $first !== null && password_verify(self::keyed($plain, $first), $hash);

            return $bare || $keyed;
        }

        $pepper = $this->peppers[$id] ?? null;
        $right = password_verify(self::keyed($plain, $pepper ?? self::NO_PEPPER), $argon);

        return $pepper !== null && $right;
    }

    public function needsRehash(string $hash): bool
    {
        [$id, $argon] = self::split($hash);

        if ($id === null) {
            return $this->config->pepper !== '' || password_needs_rehash($hash, PASSWORD_ARGON2ID, $this->cost);
        }

        return $this->config->pepper === '' || $id !== $this->config->pepperId || password_needs_rehash($argon, PASSWORD_ARGON2ID, $this->cost);
    }

    /**
     * @return array{int|null, string}
     */
    private static function split(string $hash): array
    {
        return preg_match('/^p([1-9][0-9]{0,4}):(.+)$/sD', $hash, $parts) === 1 ? [(int) $parts[1], $parts[2]] : [null, $hash];
    }

    private static function keyed(#[SensitiveParameter] string $plain, #[SensitiveParameter] string $pepper): string
    {
        return base64_encode(hash_hmac('sha256', $plain, $pepper, true));
    }
}
