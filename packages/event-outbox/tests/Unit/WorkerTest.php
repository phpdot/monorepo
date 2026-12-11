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

use Closure;
use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\PermanentFailure;
use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationStatus;
use PHPdot\Contracts\Logs\TraceKernelInterface;
use PHPdot\Contracts\Logs\WriterInterface;
use PHPdot\Contracts\Security\ActorRunnerInterface;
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
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPdot\Logs\TraceKernel;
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

        self::assertSame(WorkOutcome::COMPLETED, $this->worker()->handle($id));
        self::assertSame(1, $this->listener->calls);
        self::assertEquals(new AccountChanged($this->envelope(), 'user-1'), $this->listener->heard[0]);
        self::assertSame([PublicationStatus::COMPLETED, ''], [$this->store->find($id)?->status, $this->store->find($id)?->payload]);
    }

    #[Test]
    public function anIdDeliveredTwiceIsHandledOnce(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $worker = $this->worker();

        self::assertSame(WorkOutcome::COMPLETED, $worker->handle($id));
        self::assertSame(WorkOutcome::SKIPPED, $worker->handle($id));
        self::assertSame(WorkOutcome::SKIPPED, $worker->handle('no-such-id'));
        self::assertSame(1, $this->listener->calls);
    }

    #[Test]
    public function aListenerThatFailedIsRunAgainAfterItsBackoff(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $worker = $this->worker();
        $this->listener->fails = new RuntimeException('The listener failed.');

        self::assertSame(WorkOutcome::RETRYING, $worker->handle($id));
        self::assertSame([PublicationStatus::PENDING, 1, 'RuntimeException: The listener failed.'], [$this->store->find($id)?->status, $this->store->find($id)?->attempts, $this->store->find($id)?->lastError]);
        self::assertSame(WorkOutcome::SKIPPED, $worker->handle($id), 'not before the relay queues it again');

        $this->listener->fails = null;
        $this->store->advance(61);
        $this->store->claim(10);

        self::assertSame(WorkOutcome::COMPLETED, $worker->handle($id));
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

        self::assertSame([WorkOutcome::RETRYING, WorkOutcome::RETRYING, WorkOutcome::FAILED], $outcomes);
        self::assertSame([PublicationStatus::FAILED, 3], [$this->store->find($id)?->status, $this->store->find($id)?->attempts]);
        self::assertSame(WorkOutcome::SKIPPED, $worker->handle($id));
        self::assertSame(3, $this->listener->calls);
    }

    #[Test]
    public function aPermanentFailureIsNotTriedAgain(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $this->listener->fails = new PermanentFailure('no such address');

        self::assertSame(WorkOutcome::FAILED, $this->worker()->handle($id));
        self::assertSame([PublicationStatus::FAILED, 1], [$this->store->find($id)?->status, $this->store->find($id)?->attempts]);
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

        self::assertSame(WorkOutcome::FAILED, $this->worker()->handle($id));
        self::assertSame(0, $this->listener->calls, 'the listener is not run a fourth time');
        self::assertStringContainsString('attempts are spent', (string) $this->store->find($id)?->lastError);
    }

    #[Test]
    public function aListenerTheApplicationDoesNotQueueIsRefused(): void
    {
        $sync = $this->queued(new AccountChanged($this->envelope(), 'user-1'), stdClass::class);
        $unknown = $this->queued(new AccountChanged($this->envelope('event-2'), 'user-1'), 'App\\Nobody');

        self::assertSame(WorkOutcome::FAILED, $this->worker()->handle($sync));
        self::assertSame(WorkOutcome::FAILED, $this->worker()->handle($unknown));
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
            self::assertSame(WorkOutcome::FAILED, $this->worker()->handle($id));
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

        self::assertSame(WorkOutcome::FAILED, $this->worker()->handle($publication->id));
        self::assertSame(PublicationStatus::FAILED, $this->store->find($publication->id)?->status);
        self::assertSame(0, $this->listener->calls);
    }

    #[Test]
    public function aListenerOfAnotherEventIsNotRunForThisOne(): void
    {
        $id = $this->queued(new ExternalAccountConnected($this->envelope(), 'user-1', 'google'));

        self::assertSame(WorkOutcome::FAILED, $this->worker()->handle($id));
        self::assertSame(0, $this->listener->calls);
    }

    #[Test]
    public function aListenerThatCannotBeCalledFailsLikeAnyOtherFailure(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'), 'NotCallable');

        self::assertSame(WorkOutcome::RETRYING, $this->worker(['NotCallable' => new stdClass()])->handle($id));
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

        self::assertSame(WorkOutcome::COMPLETED, $worker->handle($id));
        self::assertSame(['before:user-1', 'listener'], $order);
    }

    #[Test]
    public function aHookThatFailsCountsAsAFailedAttempt(): void
    {
        $id = $this->queued(new AccountChanged($this->envelope(), 'user-1'));
        $worker = new Worker($this->store, $this->serializer, $this->listeners, new Services([CountingListener::class => $this->listener]), static function (): never {
            throw new RuntimeException('no such user');
        });

        self::assertSame(WorkOutcome::RETRYING, $worker->handle($id));
        self::assertSame(0, $this->listener->calls);
    }

    #[Test]
    public function theListenerRunsAsWhoeverCausedTheEventAndUnderItsTrace(): void
    {
        $order = [];
        $id = $this->queued(new AccountChanged(new Envelope('event-1', '2026-11-12 00:00:00+00', null, 'user:42', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'), 'user-1'));
        $listener = static function () use (&$order): void {
            $order[] = 'listener';
        };
        $before = static function () use (&$order): void {
            $order[] = 'before';
        };

        $worker = new Worker($this->store, $this->serializer, $this->listeners, new Services([
            CountingListener::class => $listener,
            ActorRunnerInterface::class => $this->actors($order),
            TraceKernelInterface::class => $this->traces($order),
        ]), $before);

        self::assertSame(WorkOutcome::COMPLETED, $worker->handle($id));
        self::assertSame([
            'trace opens: ' . CountingListener::class . ' continuing 00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
            'runs as user:42',
            'before',
            'listener',
            'stops running as user:42',
            'trace closes',
        ], $order);
    }

    #[Test]
    public function anEventNobodyCausedRunsAsWhateverTheWorkerItselfRunsAs(): void
    {
        $order = [];
        $id = $this->queued(new AccountChanged(new Envelope('event-1', '2026-11-12 00:00:00+00', null, null, ''), 'user-1'));

        $worker = new Worker($this->store, $this->serializer, $this->listeners, new Services([
            CountingListener::class => $this->listener,
            ActorRunnerInterface::class => $this->actors($order),
            TraceKernelInterface::class => $this->traces($order),
        ]));

        self::assertSame(WorkOutcome::COMPLETED, $worker->handle($id));
        self::assertSame(['trace opens: ' . CountingListener::class . ' continuing nothing', 'trace closes'], $order);
        self::assertSame(1, $this->listener->calls);
    }

    #[Test]
    public function anActorThatNamesNobodyCountsAsAFailedAttemptAndTheListenerDoesNotRun(): void
    {
        $id = $this->queued(new AccountChanged(new Envelope('event-1', '2026-11-12 00:00:00+00', null, 'alien:9', ''), 'user-1'));
        $refusing = new class implements ActorRunnerInterface {
            public function runAs(string $actor, callable $work): mixed
            {
                throw new RuntimeException("nobody is named {$actor}");
            }
        };

        $worker = new Worker($this->store, $this->serializer, $this->listeners, new Services([CountingListener::class => $this->listener, ActorRunnerInterface::class => $refusing]));

        self::assertSame(WorkOutcome::RETRYING, $worker->handle($id));
        self::assertSame(0, $this->listener->calls);
        self::assertStringContainsString('nobody is named alien:9', (string) $this->store->find($id)?->lastError);
    }

    #[Test]
    public function aFailingListenerIsRecordedInsideItsTraceAndTheActorIsLeftBehind(): void
    {
        $order = [];
        $id = $this->queued(new AccountChanged(new Envelope('event-1', '2026-11-12 00:00:00+00', null, 'user:42', ''), 'user-1'));
        $listener = static function (): never {
            throw new RuntimeException('the mail server is down');
        };

        $worker = new Worker($this->store, $this->serializer, $this->listeners, new Services([
            CountingListener::class => $listener,
            ActorRunnerInterface::class => $this->actors($order),
            TraceKernelInterface::class => $this->traces($order),
        ]));

        self::assertSame(WorkOutcome::RETRYING, $worker->handle($id));
        self::assertSame(['trace opens: ' . CountingListener::class . ' continuing nothing', 'runs as user:42', 'stops running as user:42', 'trace closes'], $order);
        self::assertSame(PublicationStatus::PENDING, $this->store->find($id)?->status);
    }

    #[Test]
    public function aFailureIsLoggedInsideTheEventsTraceAndTheListenersSpanEndsInError(): void
    {
        $writer = new class implements WriterInterface {
            /** @var list<array<string, mixed>> */
            public array $records = [];

            public function write(array $record): void
            {
                $this->records[] = $record;
            }
        };
        $scope = new ScopeManager(new ArrayContextProvider());
        $id = $this->queued(new AccountChanged(new Envelope('event-1', '2026-11-12 00:00:00+00', null, null, '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'), 'user-1'));
        $listener = static function (): never {
            throw new RuntimeException('the mail server is down');
        };

        $worker = new Worker(
            $this->store,
            $this->serializer,
            $this->listeners,
            new Services([CountingListener::class => $listener, TraceKernelInterface::class => new TraceKernel($scope, $writer)]),
            null,
            new CoreTracer($scope, $writer),
        );

        self::assertSame(WorkOutcome::RETRYING, $worker->handle($id));

        $spans = array_values(array_filter($writer->records, static fn(array $record): bool => $record['type'] === 'span'));
        $logs = array_values(array_filter($writer->records, static fn(array $record): bool => $record['type'] === 'log'));

        self::assertCount(1, $spans);
        self::assertSame(CountingListener::class, $spans[0]['name']);
        self::assertSame('0af7651916cd43dd8448eb211c80319c', $spans[0]['trace_id']);
        self::assertSame('error', $spans[0]['status']);
        self::assertCount(1, $logs);
        self::assertSame('0af7651916cd43dd8448eb211c80319c', $logs[0]['trace_id']);
    }

    /**
     * @param list<string> $order
     */
    private function actors(array &$order): ActorRunnerInterface
    {
        $record = static function (string $line) use (&$order): void {
            $order[] = $line;
        };

        return new class ($record) implements ActorRunnerInterface {
            /**
             * @param Closure(string): void $record
             */
            public function __construct(private Closure $record) {}

            public function runAs(string $actor, callable $work): mixed
            {
                ($this->record)("runs as {$actor}");

                try {
                    return $work();
                } finally {
                    ($this->record)("stops running as {$actor}");
                }
            }
        };
    }

    /**
     * @param list<string> $order
     */
    private function traces(array &$order): TraceKernelInterface
    {
        $record = static function (string $line) use (&$order): void {
            $order[] = $line;
        };

        return new class ($record) implements TraceKernelInterface {
            /**
             * @param Closure(string): void $record
             */
            public function __construct(private Closure $record) {}

            public function handle(string $name, callable $work, string|null $traceparent = null, string|null $tracestate = null): mixed
            {
                ($this->record)("trace opens: {$name} continuing " . ($traceparent ?? 'nothing'));

                try {
                    return $work();
                } finally {
                    ($this->record)('trace closes');
                }
            }
        };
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
