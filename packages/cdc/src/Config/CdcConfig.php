<?php

declare(strict_types=1);

/**
 * Where the #[OnChange] listeners live.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Config;

use PHPdot\Container\Attribute\Config;

#[Config('cdc')]
final readonly class CdcConfig
{
    /**
     * @param list<string> $paths The absolute folders scanned for #[OnChange] listeners
     */
    public function __construct(
        public array $paths = [],
    ) {}
}
