<?php

declare(strict_types=1);

/**
 * A listener marked async is not run by the dispatcher: one publication per such listener is
 * handed to the publication store, which keeps it with the caller's transaction.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Tests\Integration;

use PHPdot\Contracts\Event\EventSerializerInterface;
use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationRecorderInterface;
use PHPdot\Contracts\Event\PublicationStatus;
use PHPdot\Event\EventDispatcher;
use PHPdot\Event\Exception\AsyncDispatchException;
use PHPdot\Event\ListenerProvider;
use PHPdot\Event\Tests\Support\CountingSerializer;
use PHPdot\Event\Tests\Support\OrderShipped;
use PHPdot\Event\Tests\Support\RecordingStore;
use PHPdot\Event\Tests\Support\RecordingTracer;
use PHPdot\Event\Tests\Support\Services;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class PublicationTest extends TestCase
{
    private RecordingStore $store;

    private CountingSerializer $serializer;

    protected function setUp(): void
    {
        $this->store = new RecordingStore();
        $this->serializer = new CountingSerializer();
    }

    #[Test]
    public function eachAsyncListenerGetsOnePublicationAndNoneIsRun(): void
    {
        $ran = [];
        $provider = new ListenerProvider();
        $provider->addListener(OrderShipped::class, 'SendMail', async: true, priority: 9);
        $provider->addListener(OrderShipped::class, 'NotifyWarehouse', async: true, delay: 3600);

        $this->dispatcher($provider, [
            'SendMail' => static function () use (&$ran): void {
                $ran[] = 'SendMail';
            },
        ])->dispatch(OrderShipped::of('o1'));

        self::assertSame([], $ran);
        self::assertCount(1, $this->store->batches, 'all of an event\'s publications are recorded together');
        self::assertSame(
            [['SendMail', 9, 0], ['NotifyWarehouse', 0, 3600]],
            array_map(static fn(Publication $one): array => [$one->listener, $one->priority, $one->delay], $this->store->recorded()),
        );

        foreach ($this->store->recorded() as $publication) {
            self::assertSame('e-o1', $publication->eventId);
            self::assertSame(OrderShipped::class, $publication->eventType);
            self::assertSame(PublicationStatus::PENDING, $publication->status);
            $payload = json_decode($publication->payload, true);
            self::assertIsArray($payload);
            self::assertSame('o1', $payload['order'] ?? null);
        }

        self::assertNotSame($this->store->recorded()[0]->id, $this->store->recorded()[1]->id);
    }

    #[Test]
    public function theEventIsSerializedOnceHoweverManyListenersItHas(): void
    {
        $provider = new ListenerProvider();
        $provider->addListener(OrderShipped::class, 'A', async: true);
        $provider->addListener(OrderShipped::class, 'B', async: true);
        $provider->addListener(OrderShipped::class, 'C', async: true);

        $this->dispatcher($provider)->dispatch(OrderShipped::of('o1'));

        self::assertSame(1, $this->serializer->serialized);
        self::assertCount(3, $this->store->recorded());
    }

    #[Test]
    public function syncListenersRunFirstAndAnEventWithoutAsyncListenersRecordsNothing(): void
    {
        $ran = [];
        $provider = new ListenerProvider();
        $provider->addListener(OrderShipped::class, 'Audit', order: 5);

        $this->dispatcher($provider, [
            'Audit' => static function () use (&$ran): void {
                $ran[] = 'Audit';
            },
        ])->dispatch(OrderShipped::of('o1'));

        self::assertSame(['Audit'], $ran);
        self::assertSame([], $this->store->batches);
        self::assertSame(0, $this->serializer->serialized);
    }

    #[Test]
    public function aListenerOrderedAfterTheOneThatStopsTheEventIsNotRecorded(): void
    {
        $provider = new ListenerProvider();
        $provider->addListener(OrderShipped::class, 'Before', order: 1, async: true);
        $provider->addListener(OrderShipped::class, 'Stopper', order: 2);
        $provider->addListener(OrderShipped::class, 'After', order: 3, async: true);

        $this->dispatcher($provider, [
            'Stopper' => static function (OrderShipped $event): void {
                $event->stopPropagation();
            },
        ])->dispatch(OrderShipped::of('o1'));

        self::assertSame(['Before'], array_map(static fn(Publication $one): string => $one->listener, $this->store->recorded()));
    }

    #[Test]
    public function aSyncListenerThatThrowsLeavesNothingRecorded(): void
    {
        $provider = new ListenerProvider();
        $provider->addListener(OrderShipped::class, 'Mail', order: 1, async: true);
        $provider->addListener(OrderShipped::class, 'Broken', order: 2);

        try {
            $this->dispatcher($provider, [
                'Broken' => static function (): never {
                    throw new RuntimeException('no stock');
                },
            ])->dispatch(OrderShipped::of('o1'));
            self::fail('The listener failure should have surfaced.');
        } catch (RuntimeException) {
            self::assertSame([], $this->store->batches);
        }
    }

    #[Test]
    public function anEventThatIsNotABackgroundEventIsRefused(): void
    {
        $provider = new ListenerProvider();
        $provider->addListener(stdClass::class, 'Mail', async: true);

        $this->expectException(AsyncDispatchException::class);
        $this->expectExceptionMessage('does not implement');

        $this->dispatcher($provider)->dispatch(new stdClass());
    }

    #[Test]
    public function withoutAPublicationStoreAnAsyncListenerIsRefusedNotRun(): void
    {
        $provider = new ListenerProvider();
        $provider->addListener(OrderShipped::class, 'Mail', async: true);
        $dispatcher = new EventDispatcher($provider, new Services(), new RecordingTracer());

        try {
            $dispatcher->dispatch(OrderShipped::of('o1'));
            self::fail('An async listener without a store should be refused.');
        } catch (AsyncDispatchException $refused) {
            self::assertStringContainsString(PublicationRecorderInterface::class, $refused->getMessage());
            self::assertSame('Mail', $refused->getHandlerClass());
            self::assertSame(OrderShipped::class, $refused->getEventClass());
        }
    }

    #[Test]
    public function aStoreThatCannotRecordFailsTheDispatchSoTheCallerRollsBack(): void
    {
        $reason = new RuntimeException('database gone');
        $this->store = new RecordingStore($reason);
        $provider = new ListenerProvider();
        $provider->addListener(OrderShipped::class, 'Mail', async: true);

        try {
            $this->dispatcher($provider)->dispatch(OrderShipped::of('o1'));
            self::fail('A failed record should surface.');
        } catch (AsyncDispatchException $failure) {
            self::assertSame($reason, $failure->getPrevious());
        }
    }

    /**
     * @param array<string, callable> $handlers
     */
    private function dispatcher(ListenerProvider $provider, array $handlers = []): EventDispatcher
    {
        return new EventDispatcher($provider, new Services($handlers + [
            PublicationRecorderInterface::class => $this->store,
            EventSerializerInterface::class => $this->serializer,
        ]), new RecordingTracer());
    }
}
