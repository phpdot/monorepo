<?php

declare(strict_types=1);

/**
 * The prefix of the limiter's counters, and the routes and paths the HTTP middleware limits.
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
     * @var array<string, array{most: int, seconds: int}>
     */
    public array $routes;

    /**
     * @param string $prefix Prefix of every counter; two applications on one store must differ
     * @param array<array-key, mixed> $paths Path prefix → ['most' => requests, 'seconds' => window], per client
     * @param string $store Where counters live: memory (one worker) or redis (shared by every server)
     * @param string|null $connection The Redis connection the redis store counts on; null for Redis's default
     * @param array<array-key, mixed> $routes Route name → ['most' => requests, 'seconds' => window], per client; a
     *                                        named route's limit is chosen before any path's
     *
     * @throws RateLimitException When the prefix, a path's limit or a route's limit is not usable
     */
    public function __construct(
        public string $prefix = 'rate',
        array $paths = [],
        public string $store = 'memory',
        public string|null $connection = null,
        array $routes = [],
    ) {
        if (!in_array($store, self::STORES, true)) {
            throw RateLimitException::invalidConfiguration('store', 'it must be one of ' . implode(', ', self::STORES) . ", \"{$store}\" given");
        }

        if (preg_match('/^[A-Za-z0-9_.:-]+$/D', $prefix) !== 1) {
            throw RateLimitException::invalidConfiguration('prefix', 'it must be letters, digits, ".", "_", ":" or "-"');
        }

        $this->paths = self::limits('paths', $paths, static fn(string $path): bool => str_starts_with($path, '/'), 'a path that starts with "/"');
        $this->routes = self::limits('routes', $routes, static fn(string $name): bool => $name !== '', 'a route\'s name');
    }

    /**
     * Each limit read and judged once, so a key or a count that cannot work stops the boot instead of a request.
     *
     * @param array<array-key, mixed> $given
     * @param callable(string): bool $keyed Whether a key is one the setting takes
     *
     * @throws RateLimitException When a key or a limit is not usable
     *
     * @return array<string, array{most: int, seconds: int}>
     */
    private static function limits(string $setting, array $given, callable $keyed, string $key): array
    {
        $limits = [];

        foreach ($given as $at => $limit) {
            $most = is_array($limit) ? ($limit['most'] ?? null) : null;
            $seconds = is_array($limit) ? ($limit['seconds'] ?? null) : null;

            if (!is_string($at) || !$keyed($at)) {
                throw RateLimitException::invalidConfiguration($setting, "every key is {$key}");
            }

            if (!is_int($most) || $most < 1 || !is_int($seconds) || $seconds < 1) {
                throw RateLimitException::invalidConfiguration("{$setting}.{$at}", 'it needs "most" and "seconds", each a whole number of at least 1');
            }

            $limits[$at] = ['most' => $most, 'seconds' => $seconds];
        }

        return $limits;
    }
}
