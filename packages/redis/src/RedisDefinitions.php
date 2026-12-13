<?php

declare(strict_types=1);

/**
 * Every Redis connection config/redis.php names, each pooled under `redis.<name>`; the default also as
 * RedisConnection itself.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Redis;

use function PHPdot\Container\scoped;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Pool\ConnectorFactory;

use function PHPdot\Pool\pooled;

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
            $definitions[RedisConnectionsConfig::id($name)] = pooled('redis.' . $name, new ConnectorFactory(
                $redis->connections[$name],
                static fn(): RedisConnector => new RedisConnector($settings),
            ));
        }

        $default = RedisConnectionsConfig::id($redis->default);
        $definitions[RedisConnection::class] = scoped(static fn(ContainerInterface $c): RedisConnection => self::connection($c, $default));

        return $definitions;
    }

    /**
     * @throws RedisException When the entry is not a Redis connection
     */
    private static function connection(ContainerInterface $container, string $id): RedisConnection
    {
        $connection = $container->get($id);

        return $connection instanceof RedisConnection
            ? $connection
            : throw new RedisException("The container entry '{$id}' is not a Redis connection.");
    }
}
