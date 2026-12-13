<?php

declare(strict_types=1);

/**
 * Every store config/cache.php names, as `cache.<name>`; the default also as StoreInterface and PSR-16's
 * CacheInterface. A store is built on first use, once per worker; a Redis store borrows the coroutine's connection
 * on every call.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache;

use PHPdot\Cache\Config\CacheConfig;
use PHPdot\Cache\Driver\ApcuDriver;
use PHPdot\Cache\Driver\ArrayDriver;
use PHPdot\Cache\Driver\FileDriver;
use PHPdot\Cache\Driver\NullDriver;
use PHPdot\Cache\Driver\RedisDriver;
use PHPdot\Cache\Exception\CacheException;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Crypt\SignerInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Redis\Config\RedisConnectionsConfig;
use PHPdot\Redis\RedisConnection;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;

#[Definitions]
final class CacheDefinitions implements DefinitionsProviderInterface
{
    /**
     * @throws CacheException When the default names no store, a store names an unknown driver or misses a setting, or
     *                        its driver needs what is not installed
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $cache = $config->dto('cache', CacheConfig::class);

        if (!isset($cache->stores[$cache->default])) {
            throw new CacheException("config/cache.php names '{$cache->default}' as its default store and defines no store by that name; it defines: " . implode(', ', array_keys($cache->stores)) . '.');
        }

        $definitions = [];

        foreach ($cache->stores as $name => $block) {
            $build = self::driver($name, $block, $config);
            $definitions[CacheConfig::id($name)] = singleton(static fn(ContainerInterface $c): Store => new Store($build($c)));
        }

        $default = CacheConfig::id($cache->default);
        $definitions[StoreInterface::class] = singleton(static fn(ContainerInterface $c): StoreInterface => self::store($c, $default));
        $definitions[CacheInterface::class] = singleton(static fn(ContainerInterface $c): CacheInterface => self::store($c, $default));

        return $definitions;
    }

    /**
     * How a store's driver is built, checked at boot so a wrong store stops it rather than its first use.
     *
     * @param array<string, mixed> $block
     *
     * @throws CacheException
     *
     * @return \Closure(ContainerInterface): DriverInterface
     */
    private static function driver(string $name, array $block, ConfigurationInterface $config): \Closure
    {
        $driver = $block['driver'] ?? null;

        return match ($driver) {
            'array' => static fn(): DriverInterface => new ArrayDriver(),
            'null' => static fn(): DriverInterface => new NullDriver(),
            'file' => self::file($name, $block),
            'redis' => self::redis($name, $block, $config),
            'apcu' => self::apcu($name, $block),
            default => throw new CacheException("config/cache.php, store '{$name}': the driver must be one of " . implode(', ', CacheConfig::DRIVERS) . ', ' . (is_string($driver) ? "'{$driver}'" : get_debug_type($driver)) . ' given.'),
        };
    }

    /**
     * @param array<string, mixed> $block
     *
     * @throws CacheException
     *
     * @return \Closure(ContainerInterface): DriverInterface
     */
    private static function file(string $name, array $block): \Closure
    {
        $path = self::setting($name, $block, 'path');

        return static fn(ContainerInterface $c): DriverInterface => new FileDriver($path, self::signer($c));
    }

    /**
     * @param array<string, mixed> $block
     *
     * @throws CacheException
     *
     * @return \Closure(ContainerInterface): DriverInterface
     */
    private static function redis(string $name, array $block, ConfigurationInterface $config): \Closure
    {
        if (!class_exists(RedisConnection::class)) {
            throw new CacheException("config/cache.php, store '{$name}': the redis driver needs phpdot/redis; install it or choose another driver.");
        }

        $connection = $block['connection'] ?? null;

        if ($connection !== null && !is_string($connection)) {
            throw new CacheException("config/cache.php, store '{$name}': 'connection' must name a Redis connection, or be null for the default.");
        }

        $prefix = self::setting($name, $block, 'prefix');
        $id = $config->dto('redis', RedisConnectionsConfig::class)->idOf($connection, "config/cache.php, store '{$name}',");

        return static fn(ContainerInterface $c): DriverInterface => new RedisDriver(
            static function () use ($c, $id): \Redis {
                $redis = $c->get($id);

                return $redis instanceof RedisConnection
                    ? $redis->getClient()
                    : throw new CacheException("The container entry '{$id}' is not a Redis connection.");
            },
            $prefix,
            self::signer($c),
        );
    }

    /**
     * @param array<string, mixed> $block
     *
     * @throws CacheException
     *
     * @return \Closure(ContainerInterface): DriverInterface
     */
    private static function apcu(string $name, array $block): \Closure
    {
        if (!extension_loaded('apcu')) {
            throw new CacheException("config/cache.php, store '{$name}': the apcu driver needs ext-apcu; install it or choose another driver.");
        }

        $prefix = self::setting($name, $block, 'prefix');

        return static fn(): DriverInterface => new ApcuDriver($prefix);
    }

    /**
     * @param array<string, mixed> $block
     *
     * @throws CacheException
     */
    private static function setting(string $name, array $block, string $key): string
    {
        $value = $block[$key] ?? null;

        return is_string($value) && $value !== ''
            ? $value
            : throw new CacheException("config/cache.php, store '{$name}': '{$key}' must be a non-empty string.");
    }

    /**
     * The application's signer when one is bound: every stored value is then signed for its key.
     */
    private static function signer(ContainerInterface $container): null|SignerInterface
    {
        if (!$container->has(SignerInterface::class)) {
            return null;
        }

        $signer = $container->get(SignerInterface::class);

        return $signer instanceof SignerInterface ? $signer : null;
    }

    /**
     * @throws CacheException
     */
    private static function store(ContainerInterface $container, string $id): Store
    {
        $store = $container->get($id);

        return $store instanceof Store ? $store : throw new CacheException("The container entry '{$id}' is not a cache store.");
    }
}
