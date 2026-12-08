<?php

declare(strict_types=1);

/**
 * A listener that counts its calls and fails on demand.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Support;

use PHPdot\Contracts\Event\AsyncEvent;
use Throwable;

final class CountingListener
{
    public int $calls = 0;

    public Throwable|null $fails = null;

    /**
     * @var list<AsyncEvent>
     */
    public array $heard = [];

    public function __invoke(AsyncEvent $event): void
    {
        $this->calls++;
        $this->heard[] = $event;

        if ($this->fails !== null) {
            throw $this->fails;
        }
    }
}
