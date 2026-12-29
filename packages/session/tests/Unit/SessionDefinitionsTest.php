<?php

declare(strict_types=1);

/**
 * The package's provider: the session contract is the request's session.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Session\SessionHandlerInterface;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Package\PackageManager;
use PHPdot\Pool\PoolRegistry;
use PHPdot\Redis\Exception\RedisException;
use PHPdot\Redis\RedisConnection;
use PHPdot\Redis\RedisDefinitions;
use PHPdot\Session\Exception\SessionConfigException;
use PHPdot\Session\Exception\SessionException;
use PHPdot\Session\Handler\ArrayHandler;
use PHPdot\Session\Handler\FileHandler;
use PHPdot\Session\Handler\RedisHandler;
use PHPdot\Session\SessionDefinitions;
use PHPdot\Session\SessionScope;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Swoole\Coroutine\run;

final class SessionDefinitionsTest extends TestCase
{
    #[Test]
    public function theContractIsTheRequestsSession(): void
    {
        $container = $this->container();
        $session = self::createStub(SessionInterface::class);
        $scope = $container->get(SessionScope::class);
        self::assertInstanceOf(SessionScope::class, $scope);

        $scope->set($session);

        self::assertSame($session, $container->get(SessionInterface::class));
    }

    #[Test]
    public function withoutASessionItThrows(): void
    {
        $this->expectException(SessionException::class);

        $this->container()->get(SessionInterface::class);
    }

    #[Test]
    public function theFileHandlerKeepsSessionsInTheSavePath(): void
    {
        $dir = sys_get_temp_dir() . '/phpdot_session_definitions_' . uniqid();
        $handler = $this->container(['savePath' => $dir])->get(SessionHandlerInterface::class);
        self::assertInstanceOf(FileHandler::class, $handler);

        $handler->write('abc123', 'payload', 60);

        self::assertSame('payload', new FileHandler($dir)->read('abc123'));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    #[Test]
    public function theArrayHandlerIsOnePerWorkerSoASessionOutlivesTheRequest(): void
    {
        $container = $this->container(['handler' => 'array']);
        $read = null;

        run(static function () use ($container): void {
            $handler = $container->get(SessionHandlerInterface::class);
            self::assertInstanceOf(ArrayHandler::class, $handler);
            $handler->write('abc123', 'payload', 60);
        });
        run(static function () use ($container, &$read): void {
            $handler = $container->get(SessionHandlerInterface::class);
            self::assertInstanceOf(ArrayHandler::class, $handler);
            $read = $handler->read('abc123');
        });

        self::assertSame('payload', $read, 'the next request reads what the last one wrote');
    }

    #[Test]
    public function theRedisHandlerWritesOnTheConnectionItNamesUnderThePrefix(): void
    {
        [$host, $port] = [getenv('REDIS_HOST'), getenv('REDIS_PORT')];
        $server = [
            'host' => is_string($host) && $host !== '' ? $host : '127.0.0.1',
            'port' => is_string($port) && $port !== '' ? (int) $port : 6379,
        ];
        $container = $this->container(
            ['handler' => 'redis', 'connection' => 'sessions', 'prefix' => 'phpdot-session-it:'],
            ['default' => 'main', 'connections' => ['main' => [...$server, 'database' => 0], 'sessions' => [...$server, 'database' => 4]]],
        );
        $seen = [];

        run(static function () use ($container, &$seen): void {
            $handler = $container->get(SessionHandlerInterface::class);
            self::assertInstanceOf(RedisHandler::class, $handler);
            $handler->write('abc123', 'payload', 60);
            $redis = $container->get('redis.sessions');
            self::assertInstanceOf(RedisConnection::class, $redis);
            $seen = [$redis->getClient()->get('phpdot-session-it:abc123'), $redis->getClient()->getDBNum()];
            $handler->destroy('abc123');

            $registry = $container->get(PoolRegistry::class);
            self::assertInstanceOf(PoolRegistry::class, $registry);
            $registry->drainAll();
        });

        self::assertSame(['payload', 4], $seen);
    }

    #[Test]
    public function anUnknownHandlerStopsTheBootNamingThoseAllowed(): void
    {
        $this->expectException(SessionConfigException::class);
        $this->expectExceptionMessage('handler must be one of redis, file, array, got "database"');

        $this->container(['handler' => 'database']);
    }

    #[Test]
    public function aConnectionRedisDoesNotDefineStopsTheBoot(): void
    {
        $this->expectException(RedisException::class);
        $this->expectExceptionMessage("config/session.php names the Redis connection 'mistyped'");

        $this->container(['handler' => 'redis', 'connection' => 'mistyped'], ['connections' => ['default' => []]]);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed>|null $redis
     */
    private function container(array $session = [], null|array $redis = null): ScopedContainer
    {
        $dir = sys_get_temp_dir() . '/phpdot_session_config_' . uniqid();
        mkdir($dir, 0o755, true);
        file_put_contents($dir . '/session.php', '<?php return ' . var_export($session, true) . ';');

        if ($redis !== null) {
            file_put_contents($dir . '/redis.php', '<?php return ' . var_export($redis, true) . ';');
        }

        $config = new Configuration($dir);
        $manifest = new PackageManager($dir)->loadedManifest();
        $builder = new ContainerBuilder()
            ->addDefinitions([SessionScope::class => scoped(), ArrayHandler::class => singleton(), Configuration::class => $config])
            ->addDefinitions(SessionDefinitions::definitions($config, $manifest));

        if ($redis !== null) {
            $builder->addDefinitions(RedisDefinitions::definitions($config, $manifest));
        }

        $container = $builder->build();
        exec('rm -rf ' . escapeshellarg($dir));

        return $container;
    }
}
