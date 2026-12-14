<?php

declare(strict_types=1);

/**
 * Loading the listener table refuses an async listener whose publications could not be recorded,
 * so the mistake stops the boot instead of the first request that dispatches the event.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Tests\Unit;

use PHPdot\Contracts\Event\EventSerializerInterface;
use PHPdot\Contracts\Event\PublicationRecorderInterface;
use PHPdot\Event\DTO\ListenerEntry;
use PHPdot\Event\Exception\ListenerException;
use PHPdot\Event\ListenerProvider;
use PHPdot\Event\Tests\Support\CountingSerializer;
use PHPdot\Event\Tests\Support\OrderShipped;
use PHPdot\Event\Tests\Support\RecordingStore;
use PHPdot\Event\Tests\Support\Services;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AsyncListenerBootCheckTest extends TestCase
{
    #[Test]
    public function anAsyncListenerWithoutAPublicationStoreStopsTheBoot(): void
    {
        $provider = new ListenerProvider(new Services([EventSerializerInterface::class => new CountingSerializer()]));

        $this->expectException(ListenerException::class);
        $this->expectExceptionMessage('no ' . PublicationRecorderInterface::class . ' is bound');

        $provider->load([new ListenerEntry(OrderShipped::class, 'SendMail', async: true)]);
    }

    #[Test]
    public function anAsyncListenerWithoutASerializerStopsTheBoot(): void
    {
        $provider = new ListenerProvider(new Services([PublicationRecorderInterface::class => new RecordingStore()]));

        $this->expectException(ListenerException::class);
        $this->expectExceptionMessage('no ' . EventSerializerInterface::class . ' is bound');

        $provider->load([new ListenerEntry(OrderShipped::class, 'SendMail', async: true)]);
    }

    #[Test]
    public function anEventTheSerializerCannotStoreStopsTheBootAndSaysWhy(): void
    {
        $provider = new ListenerProvider(new Services([
            PublicationRecorderInterface::class => new RecordingStore(),
            EventSerializerInterface::class => new CountingSerializer([OrderShipped::class]),
        ]));

        try {
            $provider->load([new ListenerEntry(OrderShipped::class, 'SendMail', async: true)]);
            self::fail('An event that cannot be stored should stop the boot.');
        } catch (ListenerException $refused) {
            self::assertStringContainsString("cannot be stored: its parameter 'user' is an object", $refused->getMessage());
            self::assertFalse($provider->hasListeners(OrderShipped::class), 'nothing was loaded');
        }
    }

    #[Test]
    public function aStorableAsyncListenerLoadsAndItsEventIsValidated(): void
    {
        $serializer = new CountingSerializer();
        $provider = new ListenerProvider(new Services([
            PublicationRecorderInterface::class => new RecordingStore(),
            EventSerializerInterface::class => $serializer,
        ]));

        $provider->load([
            new ListenerEntry(OrderShipped::class, 'SendMail', async: true),
            new ListenerEntry(OrderShipped::class, 'Audit'),
        ]);

        self::assertSame([OrderShipped::class], $serializer->validated);
        self::assertCount(2, $provider->entriesForEvent(OrderShipped::of('o1')));
    }

    #[Test]
    public function syncListenersAndDisabledAsyncOnesNeedNoStore(): void
    {
        $provider = new ListenerProvider(new Services());

        $provider->load([
            new ListenerEntry(OrderShipped::class, 'Audit'),
            new ListenerEntry(OrderShipped::class, 'SendMail', async: true, enabled: false),
        ]);

        self::assertTrue($provider->hasListeners(OrderShipped::class));
    }

    #[Test]
    public function aProviderWithoutAContainerChecksNothing(): void
    {
        $provider = new ListenerProvider();

        $provider->load([new ListenerEntry(OrderShipped::class, 'SendMail', async: true)]);

        self::assertTrue($provider->hasListeners(OrderShipped::class));
    }
}
