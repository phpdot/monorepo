<?php

declare(strict_types=1);

/**
 * What the listeners in a test were told, in order.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support;

final class Heard
{
    /**
     * @var list<array{string, object}>
     */
    public array $changes = [];

    public function by(string $listener, object $change): void
    {
        $this->changes[] = [$listener, $change];
    }
}
