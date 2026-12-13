<?php

declare(strict_types=1);

/**
 * A package listener of the worker's exit.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\NoSilentWiring\Listeners;

use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerExiting;

#[ServerListener]
final class OnExit
{
    public function __invoke(WorkerExiting $event): void {}
}
