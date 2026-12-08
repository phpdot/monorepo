<?php

declare(strict_types=1);

/**
 * Keeps a count: hears folder updates and every message change, in time and late.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Listeners;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowChanged;
use PHPdot\Cdc\RowLate;
use PHPdot\Cdc\Tests\Support\Heard;

#[OnChange('mail.folders', actions: ['update'])]
#[OnChange('mail.messages')]
final readonly class CountsFolders
{
    public function __construct(
        private Heard $heard,
    ) {}

    public function __invoke(RowChanged|RowLate $change): void
    {
        $this->heard->by(self::class, $change);
    }
}
