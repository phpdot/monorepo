<?php

declare(strict_types=1);

/**
 * One #[OnChange] on one class: whose changes it hears, and which actions.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

final readonly class ChangeListener
{
    /**
     * @param string $table schema.table
     * @param list<string> $actions
     * @param class-string $listener
     */
    public function __construct(
        public string $table,
        public array $actions,
        public string $listener,
    ) {}
}
