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
use PHPdot\Cdc\RowsChanged;

final class Heard
{
    /**
     * @var list<array{string, RowChanged}>
     */
    public array $changes = [];

    /**
     * @var list<array{string, RowsChanged}>
     */
    public array $batches = [];

    public function by(string $listener, RowChanged $change): void
    {
        $this->changes[] = [$listener, $change];
    }

    public function together(string $listener, RowsChanged $changes): void
    {
        $this->batches[] = [$listener, $changes];
    }
}
