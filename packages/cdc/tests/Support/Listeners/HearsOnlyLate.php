<?php

declare(strict_types=1);

/**
 * Hears posts only when the change came late.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Listeners;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowLate;
use PHPdot\Cdc\Tests\Support\Heard;

#[OnChange('public.posts')]
final readonly class HearsOnlyLate
{
    public function __construct(
        private Heard $heard,
    ) {}

    public function __invoke(RowLate $change): void
    {
        $this->heard->by(self::class, $change);
    }
}
