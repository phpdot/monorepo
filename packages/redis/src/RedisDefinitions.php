<?php

declare(strict_types=1);

/**
 * Every Redis connection config/redis.php names, each pooled under `redis.<name>`; the default also as
 * RedisConnection itself.
 *
 * What a coroutine gets holds none of the pool's connections: each command takes one and gives it back, so nobody
 * keeps Redis while waiting for something else, and two that hold what the other waits for cannot come about. Outside
 * a coroutine there is no pool to share, and the entry is one connection of its own, closed with its context.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Redis;

use PHPdot\Container\Definition\ScopedDefinition;

use function PHPdot\Container\scoped;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Pool\ConnectorFactory;

use function PHPdot\Pool\registryOf;

use PHPdot\Redis\Config\RedisConfig;
use PHPdot\Redis\Config\RedisConnectionsConfig;
use PHPdot\Redis\Exception\RedisException;
use Psr\Container\ContainerInterface;

#[Definitions]
final class RedisDefinitions implements DefinitionsProviderInterface
{
    /**
     * @throws RedisException When phpdot/pool is not installed, or the default names no connection
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        if (!function_exists('PHPdot\\Pool\\pooled')) {
            throw new RedisException('phpdot/redis pools every connection: install phpdot/pool. A connection per request is never chosen silently.');
        }

        $redis = $config->dto('redis', RedisConnectionsConfig::class);

        if (!$redis->has($redis->default)) {
            throw new RedisException("config/redis.php names '{$redis->default}' as its default connection and defines no connection by that name.");
        }

        $definitions = [];

        foreach (array_keys($redis->connections) as $name) {
            $settings = $redis->settings($name);
            $definitions[RedisConnectionsConfig::id($name)] = self::pooled('redis.' . $name, $settings, new ConnectorFactory(
                $redis->connections[$name],
                static fn(): RedisConnector => new RedisConnector($settings),
            ));
        }

        $default = RedisConnectionsConfig::id($redis->default);
        $definitions[RedisConnection::class] = scoped(static fn(ContainerInterface $c): RedisConnection => self::connection($c, $default));

        return $definitions;
    }

    private static function pooled(string $pool, RedisConfig $settings, ConnectorFactory $connector): ScopedDefinition
    {
        return scoped(
            static function (ContainerInterface $c) use ($pool, $settings, $connector): RedisConnection {
                $registry = registryOf($c);
                $borrow = static fn(): RedisConnection => self::narrowed($registry->connection($pool, $connector), "The pool '{$pool}'");

                return $registry->coroutine() === null ? $borrow() : RedisConnection::lent(
                    $settings,
                    $borrow,
                    static fn(RedisConnection $connection) => $registry->release($pool, $connector, $connection),
                    $registry->coroutine(...),
                );
            },
            static function (object $connection, ContainerInterface $c) use ($pool, $connector): void {
                if ($connection instanceof RedisConnection && !$connection->isLent()) {
                    registryOf($c)->release($pool, $connector, $connection);
                }
            },
        );
    }

    /**
     * @throws RedisException When the entry is not a Redis connection
     */
    private static function connection(ContainerInterface $container, string $id): RedisConnection
    {
        return self::narrowed($container->get($id), "The container entry '{$id}'");
    }

    /**
     * @throws RedisException When it is not a Redis connection
     */
    private static function narrowed(mixed $connection, string $what): RedisConnection
    {
        return $connection instanceof RedisConnection ? $connection : throw new RedisException("{$what} is not a Redis connection.");
    }
}
