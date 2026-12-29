<?php

declare(strict_types=1);

namespace PHPdot\RateLimit\Tests\Integration;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Package\PackageManager;
use PHPdot\Pool\PoolRegistry;
use PHPdot\RateLimit\Contract\LimitStoreInterface;
use PHPdot\RateLimit\Exception\RateLimitException;
use PHPdot\RateLimit\RateLimitDefinitions;
use PHPdot\RateLimit\Store\MemoryLimitStore;
use PHPdot\RateLimit\Store\RedisLimitStore;
use PHPdot\Redis\Exception\RedisException;
use PHPdot\Redis\RedisConnection;
use PHPdot\Redis\RedisDefinitions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

use function Swoole\Coroutine\run;

final class RateLimitDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_rate_limit_definitions_' . uniqid();
        mkdir($this->dir, 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function theDefaultStoreCountsInTheWorkersMemory(): void
    {
        self::assertInstanceOf(MemoryLimitStore::class, $this->container([])->get(LimitStoreInterface::class));
    }

    #[Test]
    public function theRedisStoreCountsOnTheConnectionItNames(): void
    {
        [$host, $port] = [getenv('REDIS_HOST'), getenv('REDIS_PORT')];
        $server = [
            'host' => is_string($host) && $host !== '' ? $host : '127.0.0.1',
            'port' => is_string($port) && $port !== '' ? (int) $port : 6379,
        ];
        $container = $this->container(
            ['store' => 'redis', 'connection' => 'limits'],
            ['default' => 'main', 'connections' => ['main' => [...$server, 'database' => 0], 'limits' => [...$server, 'database' => 5]]],
        );
        $seen = [];

        run(static function () use ($container, &$seen): void {
            $store = $container->get(LimitStoreInterface::class);
            self::assertInstanceOf(RedisLimitStore::class, $store);
            $redis = $container->get('redis.limits');
            self::assertInstanceOf(RedisConnection::class, $redis);
            $key = 'phpdot-rate-it:' . uniqid();

            $seen = [$store->count($key, 60), $store->count($key, 60), $redis->getClient()->get($key)];
            $store->clear($key);

            $registry = $container->get(PoolRegistry::class);
            self::assertInstanceOf(PoolRegistry::class, $registry);
            $registry->drainAll();
        });

        self::assertSame([1, 2, '2'], $seen);
    }

    #[Test]
    public function anUnknownStoreStopsTheBootNamingThoseAllowed(): void
    {
        $this->expectException(RateLimitException::class);
        $this->expectExceptionMessage('it must be one of memory, redis, "database" given');

        $this->container(['store' => 'database']);
    }

    #[Test]
    public function aConnectionRedisDoesNotDefineStopsTheBoot(): void
    {
        $this->expectException(RedisException::class);
        $this->expectExceptionMessage("config/rate-limit.php names the Redis connection 'mistyped'");

        $this->container(['store' => 'redis', 'connection' => 'mistyped'], ['connections' => ['default' => []]]);
    }

    /**
     * @param array<string, mixed> $limits
     * @param array<string, mixed>|null $redis
     */
    private function container(array $limits, null|array $redis = null): ContainerInterface
    {
        file_put_contents($this->dir . '/rate-limit.php', '<?php return ' . var_export($limits, true) . ';');

        if ($redis !== null) {
            file_put_contents($this->dir . '/redis.php', '<?php return ' . var_export($redis, true) . ';');
        }

        $config = new Configuration($this->dir);
        $manifest = new PackageManager($this->dir)->loadedManifest();
        $builder = new ContainerBuilder();
        $builder->addDefinitions([Configuration::class => $config]);
        $builder->addDefinitions(RateLimitDefinitions::definitions($config, $manifest));

        if ($redis !== null) {
            $builder->addDefinitions(RedisDefinitions::definitions($config, $manifest));
        }

        return $builder->build();
    }
}
