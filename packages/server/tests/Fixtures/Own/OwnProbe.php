<?php

declare(strict_types=1);

namespace PHPdot\Server\Tests\Fixtures\Own;

use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerStarted;

/**
 * An application's own #[ServerListener], also named by a package
 * route, so the factory must subscribe it once — discoverable by the token
 * scan and autoloadable by name.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */
#[ServerListener]
final class OwnProbe
{
    /**
     * Record nothing; existence and signature are the fixture.
     *
     * @param WorkerStarted $event The lifecycle event
     *
     * @return void
     */
    public function __invoke(WorkerStarted $event): void {}
}
