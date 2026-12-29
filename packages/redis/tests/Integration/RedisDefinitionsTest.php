<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Redis\Tests\Integration;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Package\PackageManager;
use PHPdot\Pool\PoolRegistry;
use PHPdot\Redis\Config\RedisConnectionsConfig;
use PHPdot\Redis\Exception\RedisException;
use PHPdot\Redis\RedisConnection;
use PHPdot\Redis\RedisConnector;
use PHPdot\Redis\RedisDefinitions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

use function Swoole\Coroutine\run;

final class RedisDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_redis_definitions_' . uniqid();
        mkdir($this->dir, 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function eachNamedConnectionIsItsOwnPoolAndTheDefaultIsAlsoTheClass(): void
    {
        $container = $this->container('main', ['main' => self::local(0), 'cache' => self::local(1)]);
        $seen = [];

        run(static function () use ($container, &$seen): void {
            $default = $container->get(RedisConnection::class);
            $main = $container->get('redis.main');
            $cache = $container->get('redis.cache');
            self::assertInstanceOf(RedisConnection::class, $main);
            self::assertInstanceOf(RedisConnection::class, $cache);

            $seen = [
                'default is main' => $default === $main,
                'cache is its own' => $cache !== $main,
                'cache database' => $cache->getClient()->getDBNum(),
                'main database' => $main->getClient()->getDBNum(),
            ];

            $registry = $container->get(PoolRegistry::class);
            self::assertInstanceOf(PoolRegistry::class, $registry);
            $registry->drainAll();
        });

        self::assertSame(['default is main' => true, 'cache is its own' => true, 'cache database' => 1, 'main database' => 0], $seen);
    }

    #[Test]
    public function insideACoroutineItHoldsNothingAndOutsideOneItIsItsOwn(): void
    {
        $alone = $this->container('main', ['main' => self::local(0)])->get(RedisConnection::class);
        self::assertInstanceOf(RedisConnection::class, $alone);
        self::assertFalse($alone->isLent());
        self::assertTrue($alone->ping());
        $container = $this->container('main', ['main' => self::local(0)]);
        $seen = [];

        run(static function () use ($container, &$seen): void {
            $registry = $container->get(PoolRegistry::class);
            self::assertInstanceOf(PoolRegistry::class, $registry);
            $connection = $container->get(RedisConnection::class);
            self::assertInstanceOf(RedisConnection::class, $connection);
            $connection->getClient()->get('phpdot:redis:nothing');
            $stats = $registry->pool('redis.main', RedisConnector::class)->stats();
            $seen = [$connection->isLent(), $stats->active, $stats->idle > 0];
            $registry->drainAll();
        });

        self::assertSame([true, 0, true], $seen);
    }

    #[Test]
    public function aFeatureAsksForAConnectionByName(): void
    {
        self::assertSame(RedisConnection::class, RedisConnectionsConfig::id(null));
        self::assertSame('redis.sessions', RedisConnectionsConfig::id('sessions'));
    }

    #[Test]
    public function aConnectionAFeatureNamesMustBeDefined(): void
    {
        $redis = new RedisConnectionsConfig(connections: ['default' => [], 'sessions' => []]);

        self::assertSame('redis.sessions', $redis->idOf('sessions', 'config/session.php'));
        self::assertSame(RedisConnection::class, $redis->idOf(null, 'config/session.php'));

        $this->expectException(RedisException::class);
        $this->expectExceptionMessage("config/session.php names the Redis connection 'sesions', which config/redis.php does not define; it defines: default, sessions.");

        $redis->idOf('sesions', 'config/session.php');
    }

    #[Test]
    public function aDefaultThatNamesNoConnectionStopsTheBoot(): void
    {
        $this->expectException(RedisException::class);
        $this->expectExceptionMessage("config/redis.php names 'gone' as its default connection");

        $this->container('gone', ['main' => self::local(0)]);
    }

    #[Test]
    public function aKeyRedisDoesNotKnowStopsTheBootNamingTheConnection(): void
    {
        $this->expectException(RedisException::class);
        $this->expectExceptionMessage("config/redis.php, connection 'cache': unknown setting 'hots'");

        $this->container('main', ['main' => self::local(0), 'cache' => ['hots' => '127.0.0.1']]);
    }

    /**
     * @param array<string, array<string, mixed>> $connections
     */
    private function container(string $default, array $connections): ContainerInterface
    {
        file_put_contents($this->dir . '/redis.php', '<?php return ' . var_export(['default' => $default, 'connections' => $connections], true) . ';');
        $config = new Configuration($this->dir);
        $builder = new ContainerBuilder();
        $builder->addDefinitions([Configuration::class => $config]);
        $builder->addDefinitions(RedisDefinitions::definitions($config, new PackageManager(__DIR__)->loadedManifest()));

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
