<?php

declare(strict_types=1);

/**
 * Counters in Redis, shared by every server. Counting and its expiry are one script, and so is
 * taking a use back, so neither can be split by another caller.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Store;

use PHPdot\RateLimit\Contract\LimitStoreInterface;
use PHPdot\RateLimit\Exception\RateLimitException;
use PHPdot\Redis\RedisConnection;
use Psr\Container\ContainerInterface;

final readonly class RedisLimitStore implements LimitStoreInterface
{
    private const string COUNT = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 or redis.call('TTL', KEYS[1]) < 0 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    private const string UNCOUNT = <<<'LUA'
        local count = tonumber(redis.call('GET', KEYS[1]) or '0')
        if count > 0 then
            return redis.call('DECR', KEYS[1])
        end
        return 0
        LUA;

    /**
     * @param ContainerInterface $container Gives the Redis connection of the coroutine that asks
     * @param string $connection The container id of the Redis connection it counts on
     */
    public function __construct(
        private ContainerInterface $container,
        private string $connection = RedisConnection::class,
    ) {}

    public function count(string $key, int $seconds): int
    {
        $count = $this->redis()->getClient()->eval(self::COUNT, [$key, max(1, $seconds)], 1);

        if (!is_int($count)) {
            throw RateLimitException::storeFailed();
        }

        return $count;
    }

    public function uncount(string $key): void
    {
        $this->redis()->getClient()->eval(self::UNCOUNT, [$key], 1);
    }

    public function used(string $key): int
    {
        $used = $this->redis()->getClient()->get($key);

        return is_numeric($used) ? max(0, (int) $used) : 0;
    }

    public function left(string $key): int
    {
        $left = $this->redis()->getClient()->ttl($key);

        return is_int($left) && $left > 0 ? $left : 0;
    }

    public function clear(string $key): void
    {
        $this->redis()->getClient()->del($key);
    }

    private function redis(): RedisConnection
    {
        $connection = $this->container->get($this->connection);

        if (!$connection instanceof RedisConnection) {
            throw RateLimitException::storeFailed();
        }

        return $connection;
    }
}
