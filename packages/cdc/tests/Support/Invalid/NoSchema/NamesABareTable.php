<?php

declare(strict_types=1);

/**
 * Names a table without its schema.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Invalid\NoSchema;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowChanged;

#[OnChange('posts')]
final readonly class NamesABareTable
{
    public function __invoke(RowChanged $change): void {}
}
