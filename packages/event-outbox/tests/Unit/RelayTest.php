<?php

declare(strict_types=1);

/**
 * The relay hands what is due to the transport, and loses nothing when the transport refuses.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Unit;

use PHPdot\Contracts\Event\Publication;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\Relay;
use PHPdot\EventOutbox\Store\InMemoryPublicationStore;
use PHPdot\EventOutbox\Tests\Support\ArrayTransport;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RelayTest extends TestCase
{
    #[Test]
    public function onlyTheIdAndThePriorityCrossTheTransportHighestPriorityFirst(): void
    {
        $store = new InMemoryPublicationStore();
        $transport = new ArrayTransport();
        $newsletter = Publication::pending('e1', 'App\\Event', 'Newsletter', '{"secret":"token"}', priority: 1);
        $reset = Publication::pending('e2', 'App\\Event', 'ResetMail', '{"secret":"token"}', priority: 10);
        $store->record([$newsletter, $reset]);

        self::assertSame(2, new Relay($store, $transport)->relay());
        self::assertSame([[$reset->id, 10], [$newsletter->id, 1]], $transport->published);
        self::assertSame(0, new Relay($store, $transport)->relay(), 'what is queued is not relayed twice');
    }

    #[Test]
    public function aPassTakesNoMoreThanItsBatch(): void
    {
        $store = new InMemoryPublicationStore();
        $transport = new ArrayTransport();
        $store->record(array_map(static fn(int $n): Publication => Publication::pending("e{$n}", 'App\\Event', 'L', '{}'), range(1, 5)));
        $relay = new Relay($store, $transport, new EventOutboxConfig(relayBatch: 2));

        self::assertSame([2, 2, 1, 0], [$relay->relay(), $relay->relay(), $relay->relay(), $relay->relay()]);
    }

    #[Test]
    public function whatTheTransportRefusedIsRelayedAgainOnceItsLeaseRunsOut(): void
    {
        $store = new InMemoryPublicationStore(new EventOutboxConfig(queuedLeaseSeconds: 60));
        $transport = new ArrayTransport();
        $transport->refuseAfter = 1;
        $store->record(array_map(static fn(int $n): Publication => Publication::pending("e{$n}", 'App\\Event', 'L', '{}'), range(1, 3)));
        $relay = new Relay($store, $transport);

        try {
            $relay->relay();
            self::fail('The refusal should surface so the pass is reported.');
        } catch (RuntimeException $refused) {
            self::assertSame('broker unreachable', $refused->getMessage());
        }

        self::assertCount(1, $transport->published);

        $transport->refuseAfter = PHP_INT_MAX;
        self::assertSame(0, $relay->relay(), 'still held by the lease');

        $store->advance(61);
        self::assertSame(3, $relay->relay(), 'all three: the one that went through was never started, so it is queued again too');
    }

    #[Test]
    public function aDelayedPublicationIsRelayedOnlyWhenDue(): void
    {
        $store = new InMemoryPublicationStore();
        $transport = new ArrayTransport();
        $store->record([Publication::pending('e1', 'App\\Event', 'Welcome', '{}', delay: 3600)]);
        $relay = new Relay($store, $transport);

        self::assertSame(0, $relay->relay());
        $store->advance(3600);
        self::assertSame(1, $relay->relay());
    }
}
