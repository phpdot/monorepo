<?php

declare(strict_types=1);

/**
 * The source when none is configured: every range is empty, so no password is found breached
 * and nothing leaves the server.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Breach;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Password\Contract\RangeSourceInterface;

#[Singleton]
#[Binds(RangeSourceInterface::class)]
final readonly class NoRangeSource implements RangeSourceInterface
{
    public function range(string $prefix): string
    {
        return '';
    }
}
