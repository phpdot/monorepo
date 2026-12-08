<?php

declare(strict_types=1);

namespace PHPdot\Event\Tests\Fixtures\Discovery\Valid;

use PHPdot\Contracts\Event\AsyncEvent;
use PHPdot\Contracts\Event\Envelope;

final class UserRegistered implements AsyncEvent
{
    public function __construct(public readonly Envelope $envelope, public string $userId) {}
}
