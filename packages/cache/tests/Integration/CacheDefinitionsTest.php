<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache\Tests\Integration;

use PHPdot\Cache\CacheDefinitions;
use PHPdot\Cache\Config\CacheConfig;
use PHPdot\Cache\Exception\CacheException;
use PHPdot\Cache\Store;
use PHPdot\Cache\StoreInterface;
use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Package\PackageManager;
use PHPdot\Pool\PoolRegistry;
use PHPdot\Redis\Exception\RedisException;
use PHPdot\Redis\RedisConnection;
use PHPdot\Redis\RedisDefinitions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;

use function Swoole\Coroutine\run;

final class CacheDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_cache_definitions_' . uniqid();
        mkdir($this->dir, 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function theDefaultStoreIsPsr16sCacheAndStoreInterfaceAndEveryNameItsOwn(): void
    {
        $container = $this->container(['default' => 'disk', 'stores' => [
            'disk' => ['driver' => 'file', 'path' => $this->dir . '/data'],
            'memory' => ['driver' => 'array'],
        ]]);

        $default = $container->get(StoreInterface::class);
        self::assertInstanceOf(Store::class, $default);
        self::assertSame($default, $container->get(CacheInterface::class));
        self::assertSame($default, $container->get(CacheConfig::id('disk')));
        self::assertNotSame($default, $container->get('cache.memory'));

        $default->set('greeting', 'hello');

        self::assertDirectoryExists($this->dir . '/data');
        $memory = $container->get('cache.memory');
        self::assertInstanceOf(Store::class, $memory);
        self::assertNull($memory->get('greeting'), 'a store keeps its own values');
    }

    #[Test]
    public function aRedisStoreBorrowsTheCoroutinesConnectionOnTheConnectionItNames(): void
    {
        $container = $this->container(
            ['default' => 'shared', 'stores' => ['shared' => ['driver' => 'redis', 'connection' => 'cache', 'prefix' => 'phpdot-cache-it:']]],
            ['default' => 'main', 'connections' => ['main' => self::local(0), 'cache' => self::local(3)]],
        );
        $seen = [];

        run(static function () use ($container, &$seen): void {
            $store = $container->get(StoreInterface::class);
            self::assertInstanceOf(Store::class, $store);
            $store->set('answer', 42);
            $redis = $container->get('redis.cache');
            self::assertInstanceOf(RedisConnection::class, $redis);

            $seen = [$store->get('answer'), $redis->getClient()->exists('phpdot-cache-it:answer')];
            $store->clear();

            $registry = $container->get(PoolRegistry::class);
            self::assertInstanceOf(PoolRegistry::class, $registry);
            $registry->drainAll();
        });

        self::assertSame([42, 1], $seen);
    }

    #[Test]
    public function aDefaultThatNamesNoStoreStopsTheBoot(): void
    {
        $this->expectException(CacheException::class);
        $this->expectExceptionMessage("names 'redis' as its default store and defines no store by that name; it defines: array.");

        $this->container(['default' => 'redis', 'stores' => ['array' => ['driver' => 'array']]]);
    }

    #[Test]
    public function anUnknownDriverStopsTheBootNamingTheDriversAllowed(): void
    {
        $this->expectException(CacheException::class);
        $this->expectExceptionMessage("store 'mem': the driver must be one of array, file, redis, apcu, null, 'memcached' given.");

        $this->container(['default' => 'mem', 'stores' => ['mem' => ['driver' => 'memcached']]]);
    }

    #[Test]
    public function theDefaultsNeedNothingOutside(): void
    {
        $defaults = new CacheConfig();

        self::assertSame('file', $defaults->default);
        self::assertSame(['array', 'file', 'null'], array_keys($defaults->stores));
    }

    #[Test]
    public function aConnectionRedisDoesNotDefineStopsTheBoot(): void
    {
        $this->expectException(RedisException::class);
        $this->expectExceptionMessage("config/cache.php, store 'shared', names the Redis connection 'mistyped'");

        $this->container(['default' => 'shared', 'stores' => ['shared' => ['driver' => 'redis', 'connection' => 'mistyped', 'prefix' => 'x:']]], ['connections' => ['default' => []]]);
    }

    /**
     * @param array<string, mixed> $cache
     * @param array<string, mixed>|null $redis
     */
    private function container(array $cache, null|array $redis = null): ContainerInterface
    {
        file_put_contents($this->dir . '/cache.php', '<?php return ' . var_export($cache, true) . ';');

        if ($redis !== null) {
            file_put_contents($this->dir . '/redis.php', '<?php return ' . var_export($redis, true) . ';');
        }

        $config = new Configuration($this->dir);
        $manifest = new PackageManager(__DIR__)->loadedManifest();
        $builder = new ContainerBuilder();
        $builder->addDefinitions([Configuration::class => $config]);
        $builder->addDefinitions(CacheDefinitions::definitions($config, $manifest));

        if ($redis !== null) {
            $builder->addDefinitions(RedisDefinitions::definitions($config, $manifest));
        }

        return $builder->build();
    }

    /**
     * @return array<string, mixed>
     */
    private static function local(int $database): array
    {
        [$host, $port] = [getenv('REDIS_HOST'), getenv('REDIS_PORT')];

        return [
            'host' => is_string($host) && $host !== '' ? $host : '127.0.0.1',
            'port' => is_string($port) && $port !== '' ? (int) $port : 6379,
            'database' => $database,
        ];
    }
}
