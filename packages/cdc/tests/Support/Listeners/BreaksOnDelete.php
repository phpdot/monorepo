<?php

declare(strict_types=1);

/**
 * Throws on every post delete.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Listeners;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowChanged;
use RuntimeException;

#[OnChange('public.posts', actions: ['delete'])]
final readonly class BreaksOnDelete
{
    public function __invoke(RowChanged $change): never
    {
        throw new RuntimeException('the listener broke');
    }
}
