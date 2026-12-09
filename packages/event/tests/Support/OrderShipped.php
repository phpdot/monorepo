<?php

declare(strict_types=1);

/**
 * A background event used by the tests.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Tests\Support;

use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Event\Event\StoppableEvent;

final class OrderShipped extends StoppableEvent implements AsyncEventInterface
{
    public function __construct(
        public readonly Envelope $envelope,
        public readonly string $order,
    ) {}

    public static function of(string $order): self
    {
        return new self(new Envelope('e-' . $order, '2026-12-08T10:00:00+00:00', null, 'u1', '00-trace-span-01'), $order);
    }
}
