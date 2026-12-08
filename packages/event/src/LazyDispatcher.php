<?php

declare(strict_types=1);

/**
 * The event dispatcher to hand a service: it reaches the real dispatcher, and whatever that needs,
 * only when an event that has a listener is dispatched. A request whose events nobody hears
 * resolves nothing.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event;

use PHPdot\Event\Exception\EventException;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class LazyDispatcher implements EventDispatcherInterface
{
    public function __construct(
        private ContainerInterface $container,
    ) {}

    /**
     * @throws EventException When the container does not yield the dispatcher
     */
    public function dispatch(object $event): object
    {
        $provider = $this->container->get(ListenerProvider::class);

        if ($provider instanceof ListenerProvider && $provider->entriesForEvent($event) === []) {
            return $event;
        }

        $dispatcher = $this->container->get(EventDispatcher::class);

        if (!$dispatcher instanceof EventDispatcher) {
            throw new EventException('The container did not yield the event dispatcher.');
        }

        return $dispatcher->dispatch($event);
    }
}
