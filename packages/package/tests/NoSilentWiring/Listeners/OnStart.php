<?php

declare(strict_types=1);

/**
 * A package listener of the worker's start.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\NoSilentWiring\Listeners;

use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerStarted;

#[ServerListener]
final class OnStart
{
    public function __invoke(WorkerStarted $event): void {}
}
