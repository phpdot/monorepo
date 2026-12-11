<?php

declare(strict_types=1);

/**
 * A PSR-16 cache kept in an array, with a clock tests move.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use Closure;
use DateInterval;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;

final class ArrayCache implements CacheInterface
{
    /**
     * @var array<string, array{value: mixed, until: int|null}>
     */
    public array $kept = [];

    /**
     * @param Closure(): int $now
     */
    public function __construct(
        private readonly Closure $now,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $found = $this->kept[$key] ?? null;

        return $found === null || ($found['until'] !== null && $found['until'] <= ($this->now)()) ? $default : $found['value'];
    }

    public function set(string $key, mixed $value, DateInterval|int|null $ttl = null): bool
    {
        $seconds = $ttl instanceof DateInterval ? new DateTimeImmutable('@0')->add($ttl)->getTimestamp() : $ttl;
        $this->kept[$key] = ['value' => $value, 'until' => $seconds === null ? null : ($this->now)() + $seconds];

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->kept[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->kept = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $found = [];

        foreach ($keys as $key) {
            $found[$key] = $this->get($key, $default);
        }

        return $found;
    }

    /**
     * @param iterable<mixed, mixed> $values
     */
    public function setMultiple(iterable $values, DateInterval|int|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                return false;
            }

            $this->set($key, $value, $ttl);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    public function has(string $key): bool
    {
        return $this->get($key, $this) !== $this;
    }
}
