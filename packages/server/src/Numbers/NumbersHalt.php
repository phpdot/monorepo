<?php

declare(strict_types=1);

/**
 * Ends a worker's rounds of numbers as it exits.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Numbers;

use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerExiting;

#[ServerListener]
final readonly class NumbersHalt
{
    public function __construct(private NumbersRound $rounds) {}

    public function __invoke(WorkerExiting $event): void
    {
        $this->rounds->halt();
    }
}
