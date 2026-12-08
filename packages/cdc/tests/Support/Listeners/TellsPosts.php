<?php

declare(strict_types=1);

/**
 * Hears every change to posts, in time only.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Listeners;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowChanged;
use PHPdot\Cdc\Tests\Support\Heard;

#[OnChange('public.posts')]
final readonly class TellsPosts
{
    public function __construct(
        private Heard $heard,
    ) {}

    public function __invoke(RowChanged $change): void
    {
        $this->heard->by(self::class, $change);
    }
}
