<?php

declare(strict_types=1);

/**
 * Runs one publication: starts it, rebuilds its event, calls its listener, and records what
 * happened. The decision is always written to the store — completed, waiting for another
 * attempt, or failed — so whatever carried the id here has nothing left to remember.
 *
 * Only a pair the application declares is ever run: the event must be a background event and
 * the listener an enabled async listener of it. A listener runs at least once: if recording its
 * success fails, the lease runs out and it is run again.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox;

use Closure;
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\EventSerializerInterface;
use PHPdot\Contracts\Event\PermanentFailure;
use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Contracts\Logs\TraceKernelInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Security\ActorRunnerInterface;
use PHPdot\Event\DTO\ListenerEntry;
use PHPdot\Event\ListenerProvider;
use PHPdot\EventOutbox\Exception\UnknownListenerException;
use PHPdot\EventOutbox\Exception\UnstorableEventException;
use Psr\Container\ContainerInterface;
use Throwable;

final readonly class Worker
{
    /**
     * @param PublicationStoreInterface $store The registry
     * @param EventSerializerInterface $serializer Rebuilds the event
     * @param ListenerProvider $listeners Knows which listeners are async, and how often each is tried
     * @param ContainerInterface $container Resolves the listener; asked for an ActorRunnerInterface and a TraceKernelInterface when they are bound
     * @param (Closure(Envelope): void)|null $before Runs before the listener, with the event's envelope
     * @param TracerInterface|null $tracer Logs failures
     */
    public function __construct(
        private PublicationStoreInterface $store,
        private EventSerializerInterface $serializer,
        private ListenerProvider $listeners,
        private ContainerInterface $container,
        private Closure|null $before = null,
        private TracerInterface|null $tracer = null,
    ) {}

    /**
     * Run the publication with that id.
     *
     * @param string $id
     *
     * @return WorkOutcome
     */
    public function handle(string $id): WorkOutcome
    {
        $publication = $this->store->start($id);

        if ($publication === null) {
            return WorkOutcome::Skipped;
        }

        try {
            [$event, $entry] = $this->open($publication);
        } catch (Throwable $refused) {
            return $this->failed($publication, $refused, true);
        }

        if ($publication->attempts > $entry->attempts) {
            return $this->failed($publication, UnknownListenerException::attemptsSpent($publication->listener, $publication->attempts - 1), true);
        }

        $traces = $this->container->has(TraceKernelInterface::class) ? $this->container->get(TraceKernelInterface::class) : null;
        $run = fn(): WorkOutcome => $this->run($publication, $event, $entry, $traces instanceof TraceKernelInterface);

        return $traces instanceof TraceKernelInterface
            ? $traces->handle($publication->listener, $run, $event->envelope->traceparent === '' ? null : $event->envelope->traceparent)
            : $run();
    }

    /**
     * Run the listener as whoever caused the event, and record how it went.
     */
    private function run(Publication $publication, AsyncEventInterface $event, ListenerEntry $entry, bool $traced): WorkOutcome
    {
        $work = function () use ($publication, $event): void {
            if ($this->before !== null) {
                ($this->before)($event->envelope);
            }

            $listener = $this->container->get($publication->listener);

            if (!is_callable($listener)) {
                throw UnknownListenerException::notCallable($publication->listener);
            }

            $listener($event);
        };

        try {
            $actors = $this->container->has(ActorRunnerInterface::class) ? $this->container->get(ActorRunnerInterface::class) : null;

            if ($actors instanceof ActorRunnerInterface && $event->envelope->actor_id !== null) {
                $actors->runAs($event->envelope->actor_id, $work);
            } else {
                $work();
            }
        } catch (Throwable $failure) {
            if ($traced) {
                $this->tracer?->current()->setStatus('error', $failure->getMessage());
            }

            return $this->failed($publication, $failure, $failure instanceof PermanentFailure || $publication->attempts >= $entry->attempts);
        }

        $this->store->complete($publication->id);

        return WorkOutcome::Completed;
    }

    /**
     * The publication's event and the listener entry that makes it runnable.
     *
     * @param Publication $publication
     *
     * @throws UnknownListenerException When the pair is not one the application declares
     * @throws Throwable When the payload is not that event
     *
     * @return array{AsyncEventInterface, ListenerEntry}
     */
    private function open(Publication $publication): array
    {
        if (!class_exists($publication->eventType) || !is_subclass_of($publication->eventType, AsyncEventInterface::class)) {
            throw UnknownListenerException::notAnEvent($publication->eventType);
        }

        $event = $this->serializer->deserialize($publication->eventType, $publication->payload);

        if (!$event instanceof $publication->eventType) {
            throw UnstorableEventException::payload($publication->eventType, 'it rebuilt as another class');
        }

        foreach ($this->listeners->entriesForEvent($event) as $entry) {
            if ($entry->handlerClass === $publication->listener && $entry->async && $entry->enabled) {
                return [$event, $entry];
            }
        }

        throw UnknownListenerException::notAListener($publication->listener, $publication->eventType);
    }

    private function failed(Publication $publication, Throwable $reason, bool $permanent): WorkOutcome
    {
        $this->store->fail($publication->id, $reason, $permanent);

        $this->tracer?->channel('event')->error($permanent ? 'event.listener_failed' : 'event.listener_retrying', [
            'publication' => $publication->id,
            'event' => $publication->eventType,
            'listener' => $publication->listener,
            'attempts' => $publication->attempts,
            'exception' => $reason::class,
        ]);

        return $permanent ? WorkOutcome::Failed : WorkOutcome::Retrying;
    }
}
