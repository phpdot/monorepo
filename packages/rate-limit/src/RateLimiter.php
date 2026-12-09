<?php

declare(strict_types=1);

/**
 * So many uses of a name in a window of seconds. A use is counted before it is judged, so a
 * burst cannot slip past the limit; the window starts at the first use and does not move.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit;

use PHPdot\Container\Attribute\Singleton;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\Contract\LimitStoreInterface;

#[Singleton]
final readonly class RateLimiter
{
    public function __construct(
        private LimitStoreInterface $store,
        private RateLimitConfig $config,
    ) {}

    /**
     * Counts one use and says whether it is within the limit.
     *
     * @param string $name What is limited, with who: 'signup:' . $clientKey
     * @param int $most The uses allowed in one window
     * @param int $seconds The window's length
     */
    public function spend(string $name, int $most, int $seconds): bool
    {
        return $this->store->count($this->key($name), $seconds) <= $most;
    }

    /**
     * Gives one use back — the password turned out right, the attempt should not count.
     */
    public function refund(string $name): void
    {
        $this->store->uncount($this->key($name));
    }

    /**
     * The seconds until the window ends, for "try again in three minutes".
     */
    public function left(string $name): int
    {
        return $this->store->left($this->key($name));
    }

    public function used(string $name): int
    {
        return $this->store->used($this->key($name));
    }

    public function clear(string $name): void
    {
        $this->store->clear($this->key($name));
    }

    private function key(string $name): string
    {
        return $this->config->prefix . ':' . $name;
    }
}
