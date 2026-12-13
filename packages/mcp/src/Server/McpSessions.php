<?php

declare(strict_types=1);

/**
 * The MCP session store: a phpdot/cache store of the endpoint's own, so a host clearing its shared cache never ends
 * a live session.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mcp\Server;

use DateInterval;
use PHPdot\Cache\StoreInterface;
use PHPdot\Mcp\Contract\McpSessionStoreInterface;

final readonly class McpSessions implements McpSessionStoreInterface
{
    public function __construct(
        private StoreInterface $store,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store->get($key, $default);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        return $this->store->set($key, $value, $ttl);
    }

    public function delete(string $key): bool
    {
        return $this->store->delete($key);
    }

    public function clear(): bool
    {
        return $this->store->clear();
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return $this->store->getMultiple($keys, $default);
    }

    /**
     * @param iterable<mixed, mixed> $values
     */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        return $this->store->setMultiple($values, $ttl);
    }

    public function deleteMultiple(iterable $keys): bool
    {
        return $this->store->deleteMultiple($keys);
    }

    public function has(string $key): bool
    {
        return $this->store->has($key);
    }
}
