<?php

declare(strict_types=1);

namespace PHPdot\Server\Tests\Unit;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Config\ServerConfig;
use PHPdot\Server\Event\LifecycleEventRegistry;
use PHPdot\Server\Event\ServerStarting;
use PHPdot\Server\Event\WorkerExiting;
use PHPdot\Server\Event\WorkerStarted;
use PHPdot\Server\Exception\ServerException;
use PHPdot\Server\Listener\ListenerBridge;
use PHPdot\Server\Listener\ListenerSignature;
use PHPdot\Server\Server;
use PHPdot\Server\Tests\Support\RecordingTracer;
use PHPdot\Server\Tests\Support\Services;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * ListenerBridge contract: events reach the listeners routed to them,
 * instances are constructed LAZILY through the container (plan lesson L2 —
 * post-fork; the bridge itself must never reflect or load a listener class,
 * it lives in the pre-fork master), a throwing listener is isolated (logged,
 * siblings still run), and a non-invokable is logged, never fatal. Routes
 * come from ListenerScan's subprocess; ListenerSignature's resolution rules
 * are covered here too.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */
final class ListenerBridgeTest extends TestCase
{
    /**
     * @var array<string, int> Container build counts per class.
     */
    public static array $built = [];

    /**
     * @var list<string> Invocation log shared by the fixture listeners.
     */
    public static array $calls = [];

    private RecordingTracer $tracer;

    protected function setUp(): void
    {
        self::$built = [];
        self::$calls = [];
        $this->tracer = new RecordingTracer();
    }

    #[Test]
    public function routesEventsToTheirListeners(): void
    {
        $bridge = new ListenerBridge($this->container(), routes: [
            WorkerStarted::class => [StartProbe::class],
            WorkerExiting::class => [ExitProbe::class],
        ]);

        $server = new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1));
        $bridge->onWorkerStart($server, 3);

        self::assertSame(['start:3'], self::$calls, 'only the WorkerStarted listener may fire');

        $bridge->onWorkerExit($server, 3);

        self::assertSame(['start:3', 'exit:3'], self::$calls, 'the WorkerExiting listener fires on exit');
    }

    #[Test]
    public function constructsListenersLazilyAndOnce(): void
    {
        $bridge = new ListenerBridge($this->container(), routes: [
            WorkerStarted::class => [StartProbe::class],
            WorkerExiting::class => [ExitProbe::class],
        ]);
        $server = new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1));

        self::assertSame([], self::$built, 'nothing may be constructed before the first event');

        $bridge->onWorkerStart($server, 1);
        $bridge->onWorkerStart($server, 1);

        self::assertSame([StartProbe::class => 1], self::$built, 'one instance, reused; unrelated listeners untouched');
    }

    #[Test]
    public function aThrowingListenerIsIsolated(): void
    {
        $bridge = new ListenerBridge($this->container(), routes: [
            WorkerStarted::class => [ThrowingProbe::class, StartProbe::class],
        ]);
        $server = new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1));

        $bridge->onWorkerStart($server, 7);

        self::assertContains('start:7', self::$calls, 'siblings must still run after a listener throws');
        self::assertCount(1, $this->tracer->logs, 'the isolated failure must be logged exactly once');
        self::assertSame(['http', 'error', 'server.listener_failed'], [$this->tracer->logs[0]['channel'], $this->tracer->logs[0]['level'], $this->tracer->logs[0]['message']]);
        self::assertSame([ThrowingProbe::class, WorkerStarted::class, 'listener exploded'], array_values($this->tracer->logs[0]['context']));
    }

    #[Test]
    public function serverStartingReachesItsListenerBeforeTheFork(): void
    {
        $bridge = new ListenerBridge($this->container(), routes: [ServerStarting::class => [StartingProbe::class]]);
        $server = new Server(Services::traced(), new ServerConfig(workerNum: 1));
        $events = new LifecycleEventRegistry();
        $events->subscribe($bridge);

        $events->beforeStart($server);

        self::assertSame(['starting'], self::$calls);
    }

    #[Test]
    public function aThrowingServerStartingListenerStopsTheStart(): void
    {
        $bridge = new ListenerBridge($this->container(), routes: [ServerStarting::class => [ThrowingStartingProbe::class]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('the table could not be made');

        $bridge->onBeforeStart(new Server(Services::traced(), new ServerConfig(workerNum: 1)));
    }

    #[Test]
    public function aNonInvokableListenerIsIsolated(): void
    {
        $bridge = new ListenerBridge($this->container(), routes: [
            WorkerStarted::class => [BrokenProbe::class, StartProbe::class],
        ]);
        $server = new Server(\PHPdot\Server\Tests\Support\Services::traced(), new ServerConfig(workerNum: 1));

        $bridge->onWorkerStart($server, 9);

        self::assertSame(['start:9'], self::$calls, 'a listener without __invoke never runs');
        self::assertCount(1, $this->tracer->logs, 'the misdeclaration must be logged exactly once');
        self::assertSame('server.listener_failed', $this->tracer->logs[0]['message']);
        self::assertIsString($this->tracer->logs[0]['context']['error']);
        self::assertStringContainsString('invokable', $this->tracer->logs[0]['context']['error']);
    }

    #[Test]
    public function aFailureWithNoTracerBoundIsNotSwallowed(): void
    {
        $bridge = new ListenerBridge($this->container(traced: false), routes: [WorkerStarted::class => [ThrowingProbe::class]]);

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('bind one in the container');

        $bridge->onWorkerStart(new Server(Services::untraced(), new ServerConfig(workerNum: 1)), 1);
    }

    #[Test]
    public function signatureResolvesTheInvokeEventType(): void
    {
        self::assertSame(WorkerStarted::class, ListenerSignature::eventTypeOf(StartProbe::class));
        self::assertSame(WorkerExiting::class, ListenerSignature::eventTypeOf(ExitProbe::class));
    }

    #[Test]
    public function signatureRejectsAMisdeclaredListener(): void
    {
        self::assertNull(ListenerSignature::eventTypeOf(BrokenProbe::class), 'no __invoke → no event');
    }

    /**
     * A counting container that builds fixture listeners on demand.
     *
     * @return ContainerInterface
     */
    private function container(bool $traced = true): ContainerInterface
    {
        return new class ($traced ? $this->tracer : null) implements ContainerInterface {
            public function __construct(private readonly TracerInterface|null $tracer) {}

            public function get(string $id): mixed
            {
                if ($id === TracerInterface::class) {
                    return $this->tracer;
                }

                ListenerBridgeTest::$built[$id] = (ListenerBridgeTest::$built[$id] ?? 0) + 1;

                return new $id();
            }

            public function has(string $id): bool
            {
                return $id === TracerInterface::class ? $this->tracer !== null : class_exists($id);
            }
        };
    }
}

#[ServerListener]
final class StartProbe
{
    public function __invoke(WorkerStarted $event): void
    {
        ListenerBridgeTest::$calls[] = 'start:' . $event->workerId;
    }
}

#[ServerListener]
final class ExitProbe
{
    public function __invoke(WorkerExiting $event): void
    {
        ListenerBridgeTest::$calls[] = 'exit:' . $event->workerId;
    }
}

#[ServerListener]
final class ThrowingProbe
{
    public function __invoke(WorkerStarted $event): void
    {
        throw new RuntimeException('listener exploded');
    }
}

#[ServerListener]
final class BrokenProbe
{
    public function handle(WorkerStarted $event): void
    {
        ListenerBridgeTest::$calls[] = 'broken';
    }
}

#[ServerListener]
final class StartingProbe
{
    public function __invoke(ServerStarting $event): void
    {
        ListenerBridgeTest::$calls[] = 'starting';
    }
}

#[ServerListener]
final class ThrowingStartingProbe
{
    public function __invoke(ServerStarting $event): void
    {
        throw new RuntimeException('the table could not be made');
    }
}
