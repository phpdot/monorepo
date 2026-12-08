<?php

declare(strict_types=1);

/**
 * Names an action that is not a row change.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Invalid\Action;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowChanged;

#[OnChange('public.posts', actions: ['insert', 'truncate'])]
final readonly class HearsTruncates
{
    public function __invoke(RowChanged $change): void {}
}
