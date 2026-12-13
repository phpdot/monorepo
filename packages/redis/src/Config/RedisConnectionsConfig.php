<?php

declare(strict_types=1);

/**
 * config/redis.php: the named Redis connections, each its own pool, and which one is the default.
 *
 * Every feature that uses Redis names its connection (cache stores, sessions, realtime), so moving one feature to
 * its own Redis server is a change of that connection's block, not of code.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Redis\Config;

use PHPdot\Container\Attribute\Config;
use PHPdot\Redis\Exception\RedisException;
use PHPdot\Redis\RedisConnection;

#[Config('redis')]
final readonly class RedisConnectionsConfig
{
    /**
     * @param string $default The connection used when a feature names none
     * @param array<string, array<string, mixed>> $connections Each connection's settings (the keys of RedisConfig), plus an optional `pool` block sizing its pool
     */
    public function __construct(
        public string $default = 'default',
        public array $connections = [
            'default' => [
                'host' => '127.0.0.1',
                'port' => 6379,
                'password' => '',
                'database' => 0,
            ],
        ],
    ) {}

    /**
     * Whether a connection of this name is defined.
     *
     * @param string $name
     *
     * @return bool
     */
    public function has(string $name): bool
    {
        return isset($this->connections[$name]);
    }

    /**
     * The settings of one connection, its `pool` block left out.
     *
     * @param string $name
     *
     * @throws RedisException When no connection has the name, or its block holds a key RedisConfig does not have
     *
     * @return RedisConfig
     */
    public function settings(string $name): RedisConfig
    {
        if (!$this->has($name)) {
            throw new RedisException("config/redis.php defines no connection named '{$name}'; it defines: " . implode(', ', array_keys($this->connections)) . '.');
        }

        $block = $this->connections[$name];
        unset($block['pool']);

        return RedisConfig::fromArray($name, $block);
    }

    /**
     * The container id of the connection a feature's config names, checked at boot: a name config/redis.php does not
     * define stops the boot here, naming the feature, rather than every request later.
     *
     * @param string|null $name The connection's name; null for the default
     * @param string $usedBy Where the name was written, such as `config/session.php`
     *
     * @throws RedisException When no connection has the name
     *
     * @return string
     */
    public function idOf(string|null $name, string $usedBy): string
    {
        if ($name !== null && !$this->has($name)) {
            throw new RedisException("{$usedBy} names the Redis connection '{$name}', which config/redis.php does not define; it defines: " . implode(', ', array_keys($this->connections)) . '.');
        }

        return self::id($name);
    }

    /**
     * The container id a feature asks for to get a connection: the default's is RedisConnection itself.
     *
     * @param string|null $name The connection's name; null for the default
     *
     * @return string
     */
    public static function id(string|null $name): string
    {
        return $name === null ? RedisConnection::class : 'redis.' . $name;
    }
}
