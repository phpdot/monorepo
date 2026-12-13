<?php

declare(strict_types=1);

namespace PHPdot\Event\Tests\Fixtures\Discovery\Package;

use PHPdot\Event\Attribute\Listener;
use PHPdot\Event\Tests\Fixtures\Discovery\Valid\OrderPlaced;

/**
 * A listener a package ships: outside every configured directory, named by the manifest.
 */
#[Listener(event: OrderPlaced::class, order: 3)]
final class ArchiveOrder
{
    public function __invoke(OrderPlaced $event): void {}
}
