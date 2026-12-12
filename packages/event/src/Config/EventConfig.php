<?php

declare(strict_types=1);

/**
 * Where the application keeps its listeners.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Config;

use PHPdot\Container\Attribute\Config;

#[Config('event')]
final readonly class EventConfig
{
    /**
     * @param list<string> $paths Absolute directories scanned for #[Listener] classes
     */
    public function __construct(
        public array $paths = [],
    ) {}
}
