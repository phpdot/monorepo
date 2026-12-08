<?php

declare(strict_types=1);

namespace PHPdot\Event\Tests\Fixtures\Discovery\Invalid\Attempts;

use PHPdot\Event\Attribute\Listener;
use PHPdot\Event\Tests\Fixtures\Discovery\Valid\UserRegistered;

#[Listener(event: UserRegistered::class, async: true, attempts: 0)]
final class NeverTried
{
    public function __invoke(UserRegistered $event): void {}
}
