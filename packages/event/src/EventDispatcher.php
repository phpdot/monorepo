<?php

declare(strict_types=1);

/**
 * PSR-14 event dispatcher with ordering, background listeners, and span
 * observability.
 *
 * Dispatch runs in two phases: every sync listener first — in order, with
 * stoppable-event semantics — then one publication per async listener is
 * handed to the bound PublicationRecorderInterface, all together. An async
 * listener is never run here: an outbox store keeps its publication with the
 * caller's transaction, a publisher sends it once that transaction commits,
 * and a worker runs it afterwards. A stopped event still records what the
 * ordering already selected.
 *
 * A sync listener that throws aborts the dispatch and surfaces as
 * ListenerException, with nothing recorded; a record that fails surfaces as
 * AsyncDispatchException, so the caller's transaction rolls back. Every
 * dispatch carries a span; every listener is an event on it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\EventSerializerInterface;
use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationRecorderInterface;
use PHPdot\Contracts\Logs\SpanInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Event\DTO\ListenerEntry;
use PHPdot\Event\Exception\AsyncDispatchException;
use PHPdot\Event\Exception\ListenerException;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\StoppableEventInterface;
use Throwable;

#[Singleton]
#[Binds(EventDispatcherInterface::class)]
final class EventDispatcher implements EventDispatcherInterface
{
    /**
     * @param ListenerProvider $provider Supplies the ordered listeners for an event
     * @param ContainerInterface $container Resolves handler classes to instances, and — at dispatch time, so the
     *                                      recorder is the one bound to the caller's database connection — the
     *                                      publication recorder and the event serializer
     * @param TracerInterface $tracer Observes dispatches and listener executions
     */
    public function __construct(
        private readonly ListenerProvider $provider,
        private readonly ContainerInterface $container,
        private readonly TracerInterface $tracer,
    ) {}

    /**
     * Dispatch an event: all sync listeners in order (stoppable semantics
     * honored), then the async listeners handed to the async backend.
     *
     * @param object $event The event
     *
     * @return object The (possibly modified) event
     */
    public function dispatch(object $event): object
    {
        $span = $this->tracer
            ->channel('queue')
            ->span('event.dispatch', 'internal')
            ->setAttribute('event.class', $event::class);

        $stoppedEarly = $event instanceof StoppableEventInterface && $event->isPropagationStopped();
        $asyncEntries = [];

        if (!$stoppedEarly) {
            foreach ($this->provider->entriesForEvent($event) as $entry) {
                if (!$entry->enabled) {
                    continue;
                }

                if ($event instanceof StoppableEventInterface && $event->isPropagationStopped()) {
                    break;
                }

                if ($entry->async) {
                    $asyncEntries[] = $entry;

                    continue;
                }

                $this->dispatchSync($event, $entry, $span);
            }
        }

        if ($asyncEntries !== []) {
            $this->record($event, $asyncEntries, $span);
        }

        $span->setAttribute('event.stopped', $event instanceof StoppableEventInterface && $event->isPropagationStopped())
            ->end();

        return $event;
    }

    /**
     * Resolve and execute one sync listener.
     *
     * @param object $event The event
     * @param ListenerEntry $entry The listener
     * @param SpanInterface $span The dispatch span
     *
     * @return void
     */
    private function dispatchSync(object $event, ListenerEntry $entry, SpanInterface $span): void
    {
        $span->addEvent('event.listener', [
            'listener' => $entry->handlerClass,
            'async' => false,
            'order' => $entry->order,
        ]);

        try {
            $handler = $this->container->get($entry->handlerClass);

            if (!is_callable($handler)) {
                throw ListenerException::notCallable($entry->handlerClass, $event::class);
            }

            $handler($event);
        } catch (ListenerException $failure) {
            $span->setAttribute('listener.error', $entry->handlerClass);
            throw $failure;
        } catch (Throwable $failure) {
            $span->setAttribute('listener.error', $entry->handlerClass);
            throw ListenerException::failed($entry->handlerClass, $event::class, $failure);
        }
    }

    /**
     * Hand one publication per async listener to the recorder, in one call.
     *
     * @param object $event The dispatched event
     * @param non-empty-list<ListenerEntry> $entries Its async listeners, in order
     * @param SpanInterface $span The dispatch span
     *
     * @throws AsyncDispatchException When the event is not a background event, no recorder or serializer is bound,
     *                                or the recorder cannot take it
     *
     * @return void
     */
    private function record(object $event, array $entries, SpanInterface $span): void
    {
        foreach ($entries as $entry) {
            $span->addEvent('event.listener', [
                'listener' => $entry->handlerClass,
                'async' => true,
                'order' => $entry->order,
                'priority' => $entry->priority,
            ]);
        }

        $first = $entries[0]->handlerClass;

        try {
            if (!$event instanceof AsyncEventInterface) {
                throw AsyncDispatchException::notAsyncEvent($first, $event::class);
            }

            $recorder = $this->container->has(PublicationRecorderInterface::class) ? $this->container->get(PublicationRecorderInterface::class) : null;
            $serializer = $this->container->has(EventSerializerInterface::class) ? $this->container->get(EventSerializerInterface::class) : null;

            if (!$recorder instanceof PublicationRecorderInterface) {
                throw AsyncDispatchException::notBound($first, $event::class, PublicationRecorderInterface::class);
            }

            if (!$serializer instanceof EventSerializerInterface) {
                throw AsyncDispatchException::notBound($first, $event::class, EventSerializerInterface::class);
            }

            $payload = $serializer->serialize($event);
            $eventId = $event->envelope->event_id;

            $recorder->record(array_map(
                static fn(ListenerEntry $entry): Publication => Publication::pending($eventId, $event::class, $entry->handlerClass, $payload, $entry->priority, $entry->delay),
                $entries,
            ));
        } catch (AsyncDispatchException $failure) {
            $span->setAttribute('listener.error', $first);
            throw $failure;
        } catch (Throwable $failure) {
            $span->setAttribute('listener.error', $first);
            throw AsyncDispatchException::publishFailed($first, $event::class, $failure);
        }
    }
}
