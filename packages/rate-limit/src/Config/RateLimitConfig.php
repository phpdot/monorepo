<?php

declare(strict_types=1);

/**
 * The prefix of the limiter's counters, and the paths the HTTP middleware limits.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Config;

use PHPdot\Container\Attribute\Config;
use PHPdot\RateLimit\Exception\RateLimitException;

#[Config('rate-limit')]
final readonly class RateLimitConfig
{
    /**
     * The stores a project chooses by name: memory counts in one worker, redis across every server.
     */
    public const array STORES = ['memory', 'redis'];

    /**
     * @var array<string, array{most: int, seconds: int}>
     */
    public array $paths;

    /**
     * @param string $prefix Prefix of every counter; two applications on one store must differ
     * @param array<array-key, mixed> $paths Path prefix → ['most' => requests, 'seconds' => window], per client
     * @param string $store Where counters live: memory (one worker) or redis (shared by every server)
     * @param string|null $connection The Redis connection the redis store counts on; null for Redis's default
     *
     * @throws RateLimitException When the prefix or a path's limit is not usable
     */
    public function __construct(
        public string $prefix = 'rate',
        array $paths = [],
        public string $store = 'memory',
        public string|null $connection = null,
    ) {
        if (!in_array($store, self::STORES, true)) {
            throw RateLimitException::invalidConfiguration('store', 'it must be one of ' . implode(', ', self::STORES) . ", \"{$store}\" given");
        }

        if (preg_match('/^[A-Za-z0-9_.:-]+$/D', $prefix) !== 1) {
            throw RateLimitException::invalidConfiguration('prefix', 'it must be letters, digits, ".", "_", ":" or "-"');
        }

        $limits = [];

        foreach ($paths as $path => $limit) {
            $most = is_array($limit) ? ($limit['most'] ?? null) : null;
            $seconds = is_array($limit) ? ($limit['seconds'] ?? null) : null;

            if (!is_string($path) || !str_starts_with($path, '/')) {
                throw RateLimitException::invalidConfiguration('paths', 'every key is a path that starts with "/"');
            }

            if (!is_int($most) || $most < 1 || !is_int($seconds) || $seconds < 1) {
                throw RateLimitException::invalidConfiguration("paths.{$path}", 'it needs "most" and "seconds", each a whole number of at least 1');
            }

            $limits[$path] = ['most' => $most, 'seconds' => $seconds];
        }

        $this->paths = $limits;
    }
}
