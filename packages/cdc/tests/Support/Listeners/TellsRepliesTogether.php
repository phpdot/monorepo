<?php

declare(strict_types=1);

/**
 * Hears every reply change a batch at a time, as a listener that tells people about a burst once.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Listeners;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowsChanged;
use PHPdot\Cdc\Tests\Support\Heard;

#[OnChange('public.replies')]
final readonly class TellsRepliesTogether
{
    public function __construct(
        private Heard $heard,
    ) {}

    public function __invoke(RowsChanged $changes): void
    {
        $this->heard->together(self::class, $changes);
    }
}
