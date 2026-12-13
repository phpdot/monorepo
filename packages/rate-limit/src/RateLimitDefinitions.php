<?php

declare(strict_types=1);

/**
 * The counter store config/rate-limit.php names: memory (one worker's, the default that needs nothing outside) or
 * redis (shared by every server, on a named Redis connection borrowed per call).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\Contract\LimitStoreInterface;
use PHPdot\RateLimit\Exception\RateLimitException;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPdot\RateLimit\Store\RedisLimitStore;
use PHPdot\Redis\Config\RedisConnectionsConfig;
use PHPdot\Redis\RedisConnection;
use Psr\Container\ContainerInterface;

#[Definitions]
final class RateLimitDefinitions implements DefinitionsProviderInterface
{
    /**
     * @throws RateLimitException When the redis store is chosen and phpdot/redis is not installed
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $limits = $config->dto('rate-limit', RateLimitConfig::class);

        if ($limits->store === 'memory') {
            return [LimitStoreInterface::class => singleton(static fn(): LimitStoreInterface => new MemoryLimitStore())];
        }

        if (!class_exists(RedisConnection::class)) {
            throw RateLimitException::invalidConfiguration('store', 'the redis store needs phpdot/redis; install it or choose "memory"');
        }

        $id = $config->dto('redis', RedisConnectionsConfig::class)->idOf($limits->connection, 'config/rate-limit.php');

        return [LimitStoreInterface::class => singleton(static fn(ContainerInterface $c): LimitStoreInterface => new RedisLimitStore($c, $id))];
    }
}
