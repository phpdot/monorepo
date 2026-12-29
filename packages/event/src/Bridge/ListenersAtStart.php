<?php

declare(strict_types=1);

/**
 * Finds the application's listeners as the worker starts, before its first request: where nothing was kept by
 * `optimize`, that goes through every source file, and the first requests would wait for it with what they hold.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Bridge;

use PHPdot\Event\ListenerProvider;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerStarted;
use Psr\Container\ContainerInterface;

#[ServerListener]
final readonly class ListenersAtStart
{
    /**
     * @param ContainerInterface $container Builds them, once for the worker
     */
    public function __construct(
        private ContainerInterface $container,
    ) {}

    /**
     * @param WorkerStarted $event The worker that started
     *
     * @return void
     */
    public function __invoke(WorkerStarted $event): void
    {
        $event->undisturbed(function (): void {
            if ($this->container->has(ListenerProvider::class)) {
                $this->container->get(ListenerProvider::class);
            }
        });
    }
}
