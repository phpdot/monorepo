<?php

declare(strict_types=1);

/**
 * Counters in this process's memory: for tests and for a single process. It is not shared
 * between workers, so it limits nothing across them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Store;

use Closure;
use PHPdot\RateLimit\Contract\LimitStoreInterface;

final class MemoryLimitStore implements LimitStoreInterface
{
    /**
     * @var array<string, array{count: int, until: int}>
     */
    private array $counters = [];

    /**
     * @param (Closure(): int)|null $clock The current time as a Unix timestamp; the system clock when null
     */
    public function __construct(
        private readonly Closure|null $clock = null,
    ) {}

    public function count(string $key, int $seconds): int
    {
        $counter = $this->living($key) ?? ['count' => 0, 'until' => $this->now() + max(1, $seconds)];
        $counter['count']++;
        $this->counters[$key] = $counter;

        return $counter['count'];
    }

    public function uncount(string $key): void
    {
        $counter = $this->living($key);

        if ($counter !== null && $counter['count'] > 0) {
            $counter['count']--;
            $this->counters[$key] = $counter;
        }
    }

    public function used(string $key): int
    {
        return $this->living($key)['count'] ?? 0;
    }

    public function left(string $key): int
    {
        $counter = $this->living($key);

        return $counter === null ? 0 : $counter['until'] - $this->now();
    }

    public function clear(string $key): void
    {
        unset($this->counters[$key]);
    }

    /**
     * @return array{count: int, until: int}|null
     */
    private function living(string $key): array|null
    {
        $counter = $this->counters[$key] ?? null;

        if ($counter !== null && $counter['until'] <= $this->now()) {
            unset($this->counters[$key]);

            return null;
        }

        return $counter;
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
