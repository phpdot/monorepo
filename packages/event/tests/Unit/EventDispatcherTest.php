<?php

declare(strict_types=1);

namespace PHPdot\Event\Tests\Unit;

use Closure;
use PHPdot\Event\DTO\ListenerEntry;
use PHPdot\Event\Event\StoppableEvent;
use PHPdot\Event\EventDispatcher;
use PHPdot\Event\Exception\ListenerException;
use PHPdot\Event\ListenerProvider;
use PHPdot\Event\Tests\Support\RecordingTracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class EventDispatcherTest extends TestCase
{
    #[Test]
    public function dispatches_to_sync_listener(): void
    {
        $called = false;
        $handler = new class (static function () use (&$called): void {
            $called = true;
        }) {
            /** @param Closure(): void $called */
            public function __construct(private Closure $called) {}

            public function __invoke(object $event): void
            {
                ($this->called)();
            }
        };

        $provider = new ListenerProvider();
        $provider->addListener(TestEvent::class, 'handler');

        $container = $this->createContainer(['handler' => $handler]);
        $dispatcher = new EventDispatcher($provider, $container, new RecordingTracer());

        $dispatcher->dispatch(new TestEvent('hello'));

        self::assertTrue($called);
    }

    #[Test]
    public function returns_the_event_object(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider, $this->createEmptyContainer(), new RecordingTracer());

        $event = new TestEvent('original');
        $returned = $dispatcher->dispatch($event);

        self::assertSame($event, $returned);
    }

    #[Test]
    public function dispatches_in_order(): void
    {
        $order = [];

        $handlerA = new class (static function (string $entry) use (&$order): void {
            $order[] = $entry;
        }) {
            /** @param Closure(string): void $order */
            public function __construct(private Closure $order) {}

            public function __invoke(object $event): void
            {
                ($this->order)('A');
            }
        };

        $handlerB = new class (static function (string $entry) use (&$order): void {
            $order[] = $entry;
        }) {
            /** @param Closure(string): void $order */
            public function __construct(private Closure $order) {}

            public function __invoke(object $event): void
            {
                ($this->order)('B');
            }
        };

        $handlerC = new class (static function (string $entry) use (&$order): void {
            $order[] = $entry;
        }) {
            /** @param Closure(string): void $order */
            public function __construct(private Closure $order) {}

            public function __invoke(object $event): void
            {
                ($this->order)('C');
            }
        };

        $provider = new ListenerProvider();
        $provider->addListener(TestEvent::class, 'handlerC', order: 3);
        $provider->addListener(TestEvent::class, 'handlerA', order: 1);
        $provider->addListener(TestEvent::class, 'handlerB', order: 2);

        $container = $this->createContainer([
            'handlerA' => $handlerA,
            'handlerB' => $handlerB,
            'handlerC' => $handlerC,
        ]);

        $dispatcher = new EventDispatcher($provider, $container, new RecordingTracer());
        $dispatcher->dispatch(new TestEvent('test'));

        self::assertSame(['A', 'B', 'C'], $order);
    }

    #[Test]
    public function stops_propagation(): void
    {
        $handlerACalled = false;
        $handlerBCalled = false;

        $handlerA = new class (static function () use (&$handlerACalled): void {
            $handlerACalled = true;
        }) {
            /** @param Closure(): void $called */
            public function __construct(private Closure $called) {}

            public function __invoke(TestStoppableEvent $event): void
            {
                ($this->called)();
                $event->stopPropagation();
            }
        };

        $handlerB = new class (static function () use (&$handlerBCalled): void {
            $handlerBCalled = true;
        }) {
            /** @param Closure(): void $called */
            public function __construct(private Closure $called) {}

            public function __invoke(object $event): void
            {
                ($this->called)();
            }
        };

        $provider = new ListenerProvider();
        $provider->addListener(TestStoppableEvent::class, 'handlerA', order: 1);
        $provider->addListener(TestStoppableEvent::class, 'handlerB', order: 2);

        $container = $this->createContainer(['handlerA' => $handlerA, 'handlerB' => $handlerB]);
        $dispatcher = new EventDispatcher($provider, $container, new RecordingTracer());

        $event = new TestStoppableEvent();
        $dispatcher->dispatch($event);

        self::assertTrue($handlerACalled);
        self::assertFalse($handlerBCalled);
        self::assertTrue($event->isPropagationStopped());
    }

    #[Test]
    public function skips_already_stopped_event(): void
    {
        $called = false;
        $handler = new class (static function () use (&$called): void {
            $called = true;
        }) {
            /** @param Closure(): void $called */
            public function __construct(private Closure $called) {}

            public function __invoke(object $event): void
            {
                ($this->called)();
            }
        };

        $provider = new ListenerProvider();
        $provider->addListener(TestStoppableEvent::class, 'handler');

        $container = $this->createContainer(['handler' => $handler]);
        $dispatcher = new EventDispatcher($provider, $container, new RecordingTracer());

        $event = new TestStoppableEvent();
        $event->stopPropagation();
        $dispatcher->dispatch($event);

        self::assertFalse($called);
    }

    #[Test]
    public function skips_disabled_listeners(): void
    {
        $called = false;
        $handler = new class (static function () use (&$called): void {
            $called = true;
        }) {
            /** @param Closure(): void $called */
            public function __construct(private Closure $called) {}

            public function __invoke(object $event): void
            {
                ($this->called)();
            }
        };

        $provider = new ListenerProvider();
        $provider->load([
            new ListenerEntry(TestEvent::class, 'handler', enabled: false),
        ]);

        $container = $this->createContainer(['handler' => $handler]);
        $dispatcher = new EventDispatcher($provider, $container, new RecordingTracer());

        $dispatcher->dispatch(new TestEvent('test'));

        self::assertFalse($called);
    }

    #[Test]
    public function throws_listener_exception_on_handler_failure(): void
    {
        $handler = new class {
            public function __invoke(object $event): void
            {
                throw new \RuntimeException('Handler broke');
            }
        };

        $provider = new ListenerProvider();
        $provider->addListener(TestEvent::class, 'broken');

        $container = $this->createContainer(['broken' => $handler]);
        $dispatcher = new EventDispatcher($provider, $container, new RecordingTracer());

        try {
            $dispatcher->dispatch(new TestEvent('fail'));
            self::fail('Expected ListenerException');
        } catch (ListenerException $e) {
            self::assertSame('broken', $e->getHandlerClass());
            self::assertSame(TestEvent::class, $e->getEventClass());
            self::assertNotNull($e->getPrevious());
        }
    }

    #[Test]
    public function throws_listener_exception_on_non_callable_handler(): void
    {
        $provider = new ListenerProvider();
        $provider->addListener(TestEvent::class, 'notCallable');

        $container = $this->createContainer(['notCallable' => 'just a string']);
        $dispatcher = new EventDispatcher($provider, $container, new RecordingTracer());

        $this->expectException(ListenerException::class);
        $this->expectExceptionMessage('not callable');
        $dispatcher->dispatch(new TestEvent('fail'));
    }

    #[Test]
    public function everyDispatchCarriesASpanWithListenerEvents(): void
    {
        $tracer = new RecordingTracer();
        $handler = new class {
            public function __invoke(object $event): void {}
        };

        $provider = new ListenerProvider();
        $provider->addListener(TestEvent::class, 'handler');

        $container = $this->createContainer(['handler' => $handler]);
        $dispatcher = new EventDispatcher($provider, $container, $tracer);

        $dispatcher->dispatch(new TestEvent('log'));

        self::assertCount(1, $tracer->spans);
        self::assertSame('event.dispatch', $tracer->spans[0]['name']);
        self::assertSame(TestEvent::class, $tracer->spans[0]['attributes']['event.class']);
        self::assertSame('event.listener', $tracer->spans[0]['events'][0]['name']);
        self::assertSame('handler', $tracer->spans[0]['events'][0]['attributes']['listener']);
    }

    #[Test]
    public function aFailedListenerMarksItsSpanEvent(): void
    {
        $tracer = new RecordingTracer();
        $handler = new class {
            public function __invoke(object $event): void
            {
                throw new \RuntimeException('broken');
            }
        };

        $provider = new ListenerProvider();
        $provider->addListener(TestEvent::class, 'broken');

        $container = $this->createContainer(['broken' => $handler]);
        $dispatcher = new EventDispatcher($provider, $container, $tracer);

        try {
            $dispatcher->dispatch(new TestEvent('fail'));
        } catch (ListenerException) {
        }

        self::assertSame('broken', $tracer->spans[0]['attributes']['listener.error']);
    }

    #[Test]
    public function dispatches_to_no_listeners_without_error(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider, $this->createEmptyContainer(), new RecordingTracer());

        $event = new TestEvent('no listeners');
        $result = $dispatcher->dispatch($event);

        self::assertSame($event, $result);
    }

    #[Test]
    public function can_modify_event_in_listeners(): void
    {
        $handler = new class {
            public function __invoke(MutableEvent $event): void
            {
                $event->value = 'modified';
            }
        };

        $provider = new ListenerProvider();
        $provider->addListener(MutableEvent::class, 'handler');

        $container = $this->createContainer(['handler' => $handler]);
        $dispatcher = new EventDispatcher($provider, $container, new RecordingTracer());

        $event = new MutableEvent();
        $dispatcher->dispatch($event);

        self::assertSame('modified', $event->value);
    }

    // ─── Helpers ───

    /**
     * @param array<string, mixed> $services
     */
    private function createContainer(array $services): ContainerInterface
    {
        return new class ($services) implements ContainerInterface {
            /** @param array<string, mixed> $services */
            public function __construct(private readonly array $services) {}

            public function get(string $id): mixed
            {
                return $this->services[$id] ?? throw new class extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {};
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };
    }

    private function createEmptyContainer(): ContainerInterface
    {
        return $this->createContainer([]);
    }
}

// ─── Test Fixtures ───

final readonly class TestEvent
{
    public function __construct(public string $data) {}
}

final class TestStoppableEvent extends StoppableEvent {}

final class MutableEvent
{
    public string $value = 'original';
}
