<?php

declare(strict_types=1);

/**
 * A Redis connection for a timer to keep: opened here and never borrowed, since a borrowed one would go back to the
 * requests while the timer still writes on it.
 *
 * Its reads and its connect are bounded whatever the settings say. A write parked on a dead socket must return by
 * itself: clearing a timer cannot recall it, and it would hold the exiting worker for as long as it stays parked. And
 * it connects once and never again by itself: a cancelled attempt that is retried parks anew, and the timer's next turn
 * is the retry.
 *
 * @internal
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Cluster;

use PHPdot\Redis\Config\RedisConfig;
use PHPdot\Redis\Config\RedisConnectionsConfig;
use PHPdot\Redis\RedisConnection;
use PHPdot\Server\Exception\ServerException;
use Psr\Container\ContainerInterface;

final class OwnRedis
{
    private const float BOUND = 2.0;

    /**
     * @param string|null $name The connection's name in config/redis.php; null for Redis's default
     *
     * @throws ServerException When the container does not give the Redis connections config
     */
    public static function open(ContainerInterface $container, string|null $name): RedisConnection
    {
        $redis = $container->get(RedisConnectionsConfig::class);

        if (!$redis instanceof RedisConnectionsConfig) {
            throw new ServerException('The container did not give the Redis connections config.');
        }

        $config = $redis->settings($name ?? $redis->default);

        return new RedisConnection(new RedisConfig(
            host: $config->host,
            port: $config->port,
            path: $config->path,
            password: $config->password,
            username: $config->username,
            database: $config->database,
            timeout: $config->timeout === 0.0 ? self::BOUND : $config->timeout,
            retryInterval: $config->retryInterval,
            readTimeout: $config->readTimeout === 0.0 ? self::BOUND : $config->readTimeout,
            tls: $config->tls,
            ssl: $config->ssl,
            maxRetries: 0,
            persistent: $config->persistent,
            context: $config->context,
        ));
    }
}
