<?php

declare(strict_types=1);

namespace PHPdot\Server\Tests\Unit;

use PHPdot\Contracts\Server\ServerListenersInterface;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\Server\Config\HttpServerConfig;
use PHPdot\Server\Config\ServerConfig;
use PHPdot\Server\Config\TcpServerConfig;
use PHPdot\Server\Event\WorkerStarted;
use PHPdot\Server\Exception\ServerException;
use PHPdot\Server\Listener\ListenerBridge;
use PHPdot\Server\Server;
use PHPdot\Server\ServerFactory;
use PHPdot\Server\Tests\Fixtures\Listener\ScanProbe;
use PHPdot\Server\Tests\Fixtures\Own\OwnProbe;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * ServerFactory assembly rules: enabled transports attach, nothing enabled
 * fails at creation time (plan lesson L3 — misconfiguration surfaces at boot,
 * never inside serve()), and listener discovery loads NOTHING into the
 * pre-fork process — a class loaded here is frozen into every worker
 * generation and reload stops applying its edits.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */
final class ServerFactoryTest extends TestCase
{
    #[Test]
    public function nothingEnabledFailsAtCreation(): void
    {
        $factory = new ServerFactory(
            new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1)),
            new HttpServerConfig(enabled: false),
            new TcpServerConfig(enabled: false),
            new ResponseFactory(),
            $this->stubContainer(),
        );

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('No transport enabled');

        $factory->create();
    }

    #[Test]
    public function enabledHttpTransportIsAttached(): void
    {
        $server = new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1));

        $factory = new ServerFactory(
            $server,
            new HttpServerConfig(enabled: true, host: '127.0.0.1', port: 18123),
            new TcpServerConfig(enabled: false),
            new ResponseFactory(),
            $this->stubContainer(),
        );

        self::assertSame($server, $factory->create());
        self::assertSame([18123], $server->httpPorts());
    }

    #[Test]
    public function disabledHttpLeavesNoHttpPorts(): void
    {
        $server = new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1));

        $factory = new ServerFactory(
            $server,
            new HttpServerConfig(enabled: false),
            new TcpServerConfig(enabled: true),
            new ResponseFactory(),
            $this->stubContainer(),
        );

        self::assertSame($server, $factory->create());
        self::assertSame([], $server->httpPorts());
    }

    #[Test]
    public function aMisdeclaredListenerStopsTheStartAndNothingIsLoadedIntoThePreForkProcess(): void
    {
        $factory = new ServerFactory(
            new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1)),
            new HttpServerConfig(enabled: true, host: '127.0.0.1', port: 18124),
            new TcpServerConfig(enabled: false),
            new ResponseFactory(),
            $this->stubContainer(),
        );

        try {
            $factory->discover([dirname(__DIR__) . '/Fixtures/Listener'])->create();
            self::fail('a misdeclared #[ServerListener] was ignored');
        } catch (ServerException $refused) {
            self::assertStringContainsString('needs __invoke(SomeLifecycleEvent $event)', $refused->getMessage());
            self::assertStringContainsString('ScanBroken', $refused->getMessage());
        }

        self::assertFalse(
            class_exists(ScanProbe::class, false),
            'create() must keep scanned listener classes OUT of the pre-fork master',
        );
    }

    #[Test]
    public function thePackagesListenersAreSubscribedWithoutAnyFolderNamedOrLoaded(): void
    {
        $routes = [WorkerStarted::class => ['Acme\\Package\\OnStart']];
        $server = new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1));

        new ServerFactory(
            $server,
            new HttpServerConfig(enabled: true, host: '127.0.0.1', port: 18125),
            new TcpServerConfig(enabled: false),
            new ResponseFactory(),
            $this->stubContainer(),
            packages: new readonly class ($routes) implements ServerListenersInterface {
                /**
                 * @param array<string, list<string>> $routes
                 */
                public function __construct(
                    private array $routes,
                ) {}

                public function routes(): array
                {
                    return $this->routes;
                }
            },
        )->create();

        $bridges = array_values(array_filter($server->events()->listeners(), static fn(object $listener): bool => $listener instanceof ListenerBridge));

        self::assertCount(1, $bridges);
        self::assertSame($routes, new \ReflectionProperty(ListenerBridge::class, 'routes')->getValue($bridges[0]));
    }

    #[Test]
    public function aListenerBothAPackageAndAnApplicationFolderNameIsSubscribedOnce(): void
    {
        $server = new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1));

        new ServerFactory(
            $server,
            new HttpServerConfig(enabled: true, host: '127.0.0.1', port: 18126),
            new TcpServerConfig(enabled: false),
            new ResponseFactory(),
            $this->stubContainer(),
            packages: new readonly class implements ServerListenersInterface {
                public function routes(): array
                {
                    return [WorkerStarted::class => ['Acme\\Package\\OnStart', OwnProbe::class]];
                }
            },
        )->discover([dirname(__DIR__) . '/Fixtures/Own'])->create();

        $bridges = array_values(array_filter($server->events()->listeners(), static fn(object $listener): bool => $listener instanceof ListenerBridge));

        self::assertCount(1, $bridges);
        self::assertSame(
            [WorkerStarted::class => ['Acme\\Package\\OnStart', OwnProbe::class]],
            new \ReflectionProperty(ListenerBridge::class, 'routes')->getValue($bridges[0]),
        );
    }

    /**
     * A container stub for factory construction — listener discovery is off
     * (no discover() call), so it is never asked for anything.
     *
     * @return ContainerInterface
     */
    private function stubContainer(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new RuntimeException("unexpected container get: {$id}");
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
    }
}
