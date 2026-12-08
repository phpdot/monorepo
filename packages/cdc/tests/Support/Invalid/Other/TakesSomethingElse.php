<?php

declare(strict_types=1);

/**
 * Accepts a change, or something that is not one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Invalid\Other;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowChanged;
use stdClass;

#[OnChange('public.posts')]
final readonly class TakesSomethingElse
{
    public function __invoke(RowChanged|stdClass $change): void {}
}
