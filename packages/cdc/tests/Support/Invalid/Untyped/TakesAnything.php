<?php

declare(strict_types=1);

/**
 * Does not say what it accepts.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Invalid\Untyped;

use PHPdot\Cdc\Attribute\OnChange;

#[OnChange('public.posts')]
final readonly class TakesAnything
{
    public function __invoke(mixed $change): void {}
}
