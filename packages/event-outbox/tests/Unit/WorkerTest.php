<?php

declare(strict_types=1);

/**
 * The worker runs a publication's listener once, retries what failed, and refuses whatever the
 * application does not declare as a background pair.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Unit;

use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\PermanentFailure;
use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationStatus;
use PHPdot\Event\ListenerProvider;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\EventSerializer;
use PHPdot\EventOutbox\Store\InMemoryPublicationStore;
use PHPdot\EventOutbox\Tests\Support\AccountChanged;
use PHPdot\EventOutbox\Tests\Support\CountingListener;
use PHPdot\EventOutbox\Tests\Support\ExternalAccountConnected;
use PHPdot\EventOutbox\Tests\Support\NotAnEvent;
use PHPdot\EventOutbox\Tests\Support\Services;
use PHPdot\EventOutbox\Worker;
use PHPdot\EventOutbox\WorkOutcome;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class WorkerTest extends TestCase
{
    private InMemoryPublicationStore $store;

    private EventSerializer $serializer;

    private CountingListener $listener;

    private ListenerProvider $listeners;

    protected function setUp(): void
    {
        $this->store = new InMemoryPublicationStore(new EventOutboxConfig(backoffSeconds: [60]));
        $this->serializer = new EventSerializer(null);
        $this->listener = new CountingListener();
        $this->listeners = new ListenerProvider();
        $this->listeners->addListener(AccountChanged::class, CountingListener::class, async: true, attempts: 3);
        $this->listeners->addListener(AccountChanged::class, stdClass::class);
        $this->listeners->addListener(AccountChanged::class, 'NotCallable', async: true);
    }

    #[Test]
    public function aPublicationIsRunAndCompleted(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));

        self::assertSame(WorkOutcome::Completed, $this->worker()->handle($id));
        self::assertSame(1, $this->listener->calls);
        self::assertEquals(new AccountChanged($this->envelope(), 'user-1'), $this->listener->heard[0]);
        self::assertSame([PublicationStatus::Completed, ''], [$this->store->find($id)?->status, $this->store->find($id)?->payload]);
    }

    #[Test]
    public function anIdDeliveredTwiceIsHandledOnce(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $worker = $this->worker();

        self::assertSame(WorkOutcome::Completed, $worker->handle($id));
        self::assertSame(WorkOutcome::Skipped, $worker->handle($id));
        self::assertSame(WorkOutcome::Skipped, $worker->handle('no-such-id'));
        self::assertSame(1, $this->listener->calls);
    }

    #[Test]
    public function aListenerThatFailedIsRunAgainAfterItsBackoff(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $worker = $this->worker();
        $this->listener->fails = new RuntimeException('The listener failed.');

        self::assertSame(WorkOutcome::Retrying, $worker->handle($id));
        self::assertSame([PublicationStatus::Pending, 1, 'RuntimeException: The listener failed.'], [$this->store->find($id)?->status, $this->store->find($id)?->attempts, $this->store->find($id)?->lastError]);
        self::assertSame(WorkOutcome::Skipped, $worker->handle($id), 'not before the relay queues it again');

        $this->listener->fails = null;
        $this->store->advance(61);
        $this->store->claim(10);

        self::assertSame(WorkOutcome::Completed, $worker->handle($id));
        self::assertSame(2, $this->listener->calls);
    }

    #[Test]
    public function aListenerThatKeepsFailingIsFailedWhenItsAttemptsAreSpent(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $worker = $this->worker();
        $this->listener->fails = new RuntimeException('still down');
        $outcomes = [];

        foreach ([1, 2, 3] as $attempt) {
            $outcomes[] = $worker->handle($id);
            $this->store->advance(61);
            $this->store->claim(10);
        }

        self::assertSame([WorkOutcome::Retrying, WorkOutcome::Retrying, WorkOutcome::Failed], $outcomes);
        self::assertSame([PublicationStatus::Failed, 3], [$this->store->find($id)?->status, $this->store->find($id)?->attempts]);
        self::assertSame(WorkOutcome::Skipped, $worker->handle($id));
        self::assertSame(3, $this->listener->calls);
    }

    #[Test]
    public function aPermanentFailureIsNotTriedAgain(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $this->listener->fails = new PermanentFailure('no such address');

        self::assertSame(WorkOutcome::Failed, $this->worker()->handle($id));
        self::assertSame([PublicationStatus::Failed, 1], [$this->store->find($id)?->status, $this->store->find($id)?->attempts]);
    }

    #[Test]
    public function aRunThatKeepsDyingMidwayStopsWhenItsAttemptsAreSpent(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));

        foreach ([1, 2, 3] as $crash) {
            $this->store->start($id);
            $this->store->advance(301);
            $this->store->claim(10);
        }

        self::assertSame(WorkOutcome::Failed, $this->worker()->handle($id));
        self::assertSame(0, $this->listener->calls, 'the listener is not run a fourth time');
        self::assertStringContainsString('attempts are spent', (string) $this->store->find($id)?->lastError);
    }

    #[Test]
    public function aListenerTheApplicationDoesNotQueueIsRefused(): void
    {
        $sync = $this->queued(new AccountChanged($this->envelope(), 'user-1'), stdClass::class);
        $unknown = $this->queued(new AccountChanged($this->envelope('event-2'), 'user-1'), 'App\\Nobody');

        self::assertSame(WorkOutcome::Failed, $this->worker()->handle($sync));
        self::assertSame(WorkOutcome::Failed, $this->worker()->handle($unknown));
        self::assertStringContainsString('is not an enabled async listener', (string) $this->store->find($sync)?->lastError);
        self::assertSame(0, $this->listener->calls);
    }

    #[Test]
    public function anEventThatIsNotABackgroundEventIsRefusedAndNothingIsBuilt(): void
    {
        $ids = [];

        foreach ([stdClass::class, NotAnEvent::class, 'SplFileObject', 'No\\Such\\Class'] as $n => $type) {
            $publication = Publication::pending("event-{$n}", $type, CountingListener::class, '{"user_id":"user-1"}');
            $this->store->record([$publication]);
            $ids[] = $publication->id;
        }

        $this->store->claim(10);

        foreach ($ids as $id) {
            self::assertSame(WorkOutcome::Failed, $this->worker()->handle($id));
            self::assertStringContainsString('is not a background event', (string) $this->store->find($id)?->lastError);
        }

        self::assertSame(0, $this->listener->calls);
    }

    #[Test]
    public function aPayloadThatIsNotTheNamedEventIsRefused(): void
    {
        $publication = Publication::pending('event-1', AccountChanged::class, CountingListener::class, '{"user_id":42}');
        $this->store->record([$publication]);
        $this->store->claim(10);

        self::assertSame(WorkOutcome::Failed, $this->worker()->handle($publication->id));
        self::assertSame(PublicationStatus::Failed, $this->store->find($publication->id)?->status);
        self::assertSame(0, $this->listener->calls);
    }

    #[Test]
    public function aListenerOfAnotherEventIsNotRunForThisOne(): void
    {
        $id = $this->queued(new ExternalAccountConnected($this->envelope(), 'user-1', 'google'));

        self::assertSame(WorkOutcome::Failed, $this->worker()->handle($id));
        self::assertSame(0, $this->listener->calls);
    }

    #[Test]
    public function aListenerThatCannotBeCalledFailsLikeAnyOtherFailure(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'), 'NotCallable');

        self::assertSame(WorkOutcome::Retrying, $this->worker(['NotCallable' => new stdClass()])->handle($id));
        self::assertStringContainsString('cannot be called', (string) $this->store->find($id)?->lastError);
    }

    #[Test]
    public function theHookRunsBeforeTheListenerWithTheEventsEnvelope(): void
    {
        $order = [];
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $listener = static function (AsyncEventInterface $event) use (&$order): void {
            $order[] = 'listener';
        };
        $before = static function (Envelope $envelope) use (&$order): void {
            $order[] = "before:{$envelope->actor_id}";
        };

        $worker = new Worker($this->store, $this->serializer, $this->listeners, new Services([CountingListener::class => $listener]), $before);

        self::assertSame(WorkOutcome::Completed, $worker->handle($id));
        self::assertSame(['before:user-1', 'listener'], $order);
    }

    #[Test]
    public function aHookThatFailsCountsAsAFailedAttempt(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $worker = new Worker($this->store, $this->serializer, $this->listeners, new Services([CountingListener::class => $this->listener]), static function (): never {
            throw new RuntimeException('no such user');
        });

        self::assertSame(WorkOutcome::Retrying, $worker->handle($id));
        self::assertSame(0, $this->listener->calls);
    }

    /**
     * @param array<string, mixed> $services
     */
    private function worker(array $services = []): Worker
    {
        return new Worker($this->store, $this->serializer, $this->listeners, new Services($services + [CountingListener::class => $this->listener]));
    }

    private function queued(AsyncEventInterface $event, string $listener = CountingListener::class): string
    {
        $publication = Publication::pending($event->envelope->event_id, $event::class, $listener, $this->serializer->serialize($event));
        $this->store->record([$publication]);
        $this->store->claim(10);

        return $publication->id;
    }

    private function envelope(string $id = 'event-1'): Envelope
    {
        return new Envelope($id, '2026-11-12 00:00:00+00', null, 'user-1', '00-trace');
    }
}
