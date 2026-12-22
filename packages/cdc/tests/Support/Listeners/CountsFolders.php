<?php

declare(strict_types=1);

/**
 * Keeps a count: hears folder updates, every message change and every like, one by one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Listeners;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowChanged;
use PHPdot\Cdc\Tests\Support\Heard;

#[OnChange('mail.folders', actions: ['update'])]
#[OnChange('mail.messages')]
#[OnChange('public.likes')]
final readonly class CountsFolders
{
    public function __construct(
        private Heard $heard,
    ) {}

    public function __invoke(RowChanged $change): void
    {
        $this->heard->by(self::class, $change);
    }
}
