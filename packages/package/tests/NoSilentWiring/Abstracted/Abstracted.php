<?php

declare(strict_types=1);

/**
 * A listener that cannot be built.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\NoSilentWiring\Abstracted;

use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerStarted;

#[ServerListener]
abstract class Abstracted
{
    public function __invoke(WorkerStarted $event): void {}
}
