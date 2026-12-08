<?php

declare(strict_types=1);

/**
 * LazyDispatcher reaches the real dispatcher only for an event that has a listener.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Tests\Unit;

use PHPdot\Event\EventDispatcher;
use PHPdot\Event\Exception\EventException;
use PHPdot\Event\LazyDispatcher;
use PHPdot\Event\ListenerProvider;
use PHPdot\Event\Tests\Support\OrderShipped;
use PHPdot\Event\Tests\Support\RecordingTracer;
use PHPdot\Event\Tests\Support\Services;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

final class LazyDispatcherTest extends TestCase
{
    #[Test]
    public function anEventNobodyHearsNeverReachesTheDispatcher(): void
    {
        $event = OrderShipped::of('o1');
        $lazy = new LazyDispatcher(new Services([ListenerProvider::class => new ListenerProvider()]));

        self::assertSame($event, $lazy->dispatch($event), 'the dispatcher is not in the container, and was not asked for');
    }

    #[Test]
    public function anEventWithAListenerIsDispatchedByTheRealDispatcher(): void
    {
        $heard = [];
        $provider = new ListenerProvider();
        $provider->addListener(OrderShipped::class, 'Audit');
        $handlers = new Services([
            'Audit' => static function (OrderShipped $event) use (&$heard): void {
                $heard[] = $event->order;
            },
        ]);
        $lazy = new LazyDispatcher(new Services([
            ListenerProvider::class => $provider,
            EventDispatcher::class => new EventDispatcher($provider, $handlers, new RecordingTracer()),
        ]));

        $lazy->dispatch(OrderShipped::of('o1'));

        self::assertSame(['o1'], $heard);
    }

    #[Test]
    public function aContainerThatYieldsSomethingElseIsRefused(): void
    {
        $provider = new ListenerProvider();
        $provider->addListener(OrderShipped::class, 'Audit');
        $lazy = new LazyDispatcher(new Services([ListenerProvider::class => $provider, EventDispatcher::class => new stdClass()]));

        $this->expectException(EventException::class);

        $lazy->dispatch(OrderShipped::of('o1'));
    }
}
