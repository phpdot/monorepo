<?php

declare(strict_types=1);

namespace PHPdot\Event\Tests\Fixtures\Discovery\Invalid\NotAsync;

use PHPdot\Event\Attribute\Listener;
use PHPdot\Event\Tests\Fixtures\Discovery\Valid\OrderPlaced;

#[Listener(event: OrderPlaced::class, async: true)]
final class QueuedForAPlainEvent
{
    public function __invoke(OrderPlaced $event): void {}
}
