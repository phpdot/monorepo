<?php

declare(strict_types=1);

/**
 * Finds the application's permissions and policies as the worker starts, before its first request: where nothing was
 * kept by `optimize`, that goes through every source file, and the first requests would wait for it with what they hold.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Bridge;

use PHPdot\Iam\Authorization\Contract\PermissionCatalogInterface;
use PHPdot\Iam\Authorization\Contract\PolicyCatalogInterface;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerStarted;
use Psr\Container\ContainerInterface;

#[ServerListener]
final readonly class DeclarationsAtStart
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
            foreach ([PermissionCatalogInterface::class, PolicyCatalogInterface::class] as $id) {
                if ($this->container->has($id)) {
                    $this->container->get($id);
                }
            }
        });
    }
}
