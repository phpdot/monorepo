<?php

declare(strict_types=1);

/**
 * A clock the test moves by hand.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class TickingClock implements ClockInterface
{
    public function __construct(
        public int $at = 1_800_000_000,
    ) {}

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $this->at);
    }

    public function pass(int $seconds): void
    {
        $this->at += $seconds;
    }
}
