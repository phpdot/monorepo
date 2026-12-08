<?php

declare(strict_types=1);

/**
 * Names no action at all.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Invalid\NoAction;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowChanged;

#[OnChange('public.posts', actions: [])]
final readonly class HearsNothing
{
    public function __invoke(RowChanged $change): void {}
}
