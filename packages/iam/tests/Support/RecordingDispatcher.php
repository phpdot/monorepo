<?php

declare(strict_types=1);

/**
 * An event dispatcher that keeps what it was given.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

final class RecordingDispatcher implements EventDispatcherInterface
{
    /**
     * @var list<object>
     */
    public array $events = [];

    public bool $fails = false;

    /**
     * @return list<object>
     */
    public function dispatched(): array
    {
        return $this->events;
    }

    public function dispatch(object $event): object
    {
        if ($this->fails) {
            throw new RuntimeException('the listener broke');
        }

        $this->events[] = $event;

        return $event;
    }
}
