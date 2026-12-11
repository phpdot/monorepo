<?php

declare(strict_types=1);

/**
 * What the listeners in a test were told, in order.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support;

use PHPdot\Cdc\RowChanged;

final class Heard
{
    /**
     * @var list<array{string, RowChanged}>
     */
    public array $changes = [];

    public function by(string $listener, RowChanged $change): void
    {
        $this->changes[] = [$listener, $change];
    }
}
