<?php

declare(strict_types=1);

/**
 * Breaks on every batch of likes, while another listener hears each like alone.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Listeners;

use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\RowsChanged;
use RuntimeException;

#[OnChange('public.likes')]
final readonly class BreaksOnLikes
{
    public function __invoke(RowsChanged $changes): never
    {
        throw new RuntimeException('the batch listener broke');
    }
}
