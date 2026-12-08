<?php

declare(strict_types=1);

/**
 * Redis cache driver using ext-redis.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache\Driver;

use PHPdot\Cache\DriverInterface;
use PHPdot\Cache\Exception\InvalidNamespaceException;
use PHPdot\Cache\Payload;
use PHPdot\Contracts\Crypt\SignerInterface;

final class RedisDriver implements DriverInterface
{
    private readonly Payload $payload;

    /**
     * Create the Redis-backed cache driver.
     *
     * @param \Redis $redis Connected Redis client.
     * @param string $prefix Key prefix the cache owns; clear() removes every key under it.
     * @param SignerInterface|null $signer Signs every value for its key when given, so a value written by anyone else is a miss.
     *
     * @throws InvalidNamespaceException When the prefix is empty.
     */
    public function __construct(
        private readonly \Redis $redis,
        private readonly string $prefix,
        SignerInterface|null $signer = null,
    ) {
        if ($prefix === '') {
            throw InvalidNamespaceException::emptyPrefix();
        }

        $this->payload = new Payload($signer);
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $key): mixed
    {
        $result = $this->redis->get($this->prefix . $key);

        if (!\is_string($result)) {
            return null;
        }

        return $this->payload->open($this->prefix . $key, $result);
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, mixed $value, int $ttl = 0): bool
    {
        $prefixed = $this->prefix . $key;
        $data = $this->payload->seal($prefixed, $value);

        if ($data === null) {
            return false;
        }

        if ($ttl > 0) {
            return $this->redis->setex($prefixed, $ttl, $data);
        }

        return $this->redis->set($prefixed, $data) !== false;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $key): bool
    {
        return $this->redis->del($this->prefix . $key) > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function clear(): bool
    {
        $cursor = null;
        $pattern = $this->prefix . '*';

        do {
            $keys = $this->redis->scan($cursor, $pattern, 1000);

            if ($keys !== false && $keys !== []) {
                $this->redis->del(...$keys);
            }
        } while ($cursor > 0);

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * {@inheritDoc}
     */
    public function getMultiple(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $prefixedKeys = \array_map(fn(string $key): string => $this->prefix . $key, $keys);
        $values = $this->redis->mget($prefixedKeys);

        $results = [];

        foreach ($keys as $i => $key) {
            $val = $values[$i] ?? false;

            $value = \is_string($val) ? $this->payload->open($this->prefix . $key, $val) : null;

            if ($value !== null) {
                $results[$key] = $value;
            }
        }

        return $results;
    }

    /**
     * {@inheritDoc}
     */
    public function setMultiple(array $values, int $ttl = 0): bool
    {
        if ($values === []) {
            return true;
        }

        $sealed = [];
        $success = true;

        foreach ($values as $key => $value) {
            $prefixed = $this->prefix . $key;
            $data = $this->payload->seal($prefixed, $value);

            if ($data === null) {
                $success = false;

                continue;
            }

            $sealed[$prefixed] = $data;
        }

        $this->redis->multi(\Redis::PIPELINE);

        foreach ($sealed as $prefixed => $data) {
            if ($ttl > 0) {
                $this->redis->setex($prefixed, $ttl, $data);
            } else {
                $this->redis->set($prefixed, $data);
            }
        }

        $this->redis->exec();

        return $success;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteMultiple(array $keys): bool
    {
        if ($keys === []) {
            return true;
        }

        $prefixedKeys = \array_map(fn(string $key): string => $this->prefix . $key, $keys);

        return $this->redis->del(...$prefixedKeys) > 0;
    }
}
