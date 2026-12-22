<?php

declare(strict_types=1);

/**
 * One #[OnChange] on one class: whose changes it hears, which actions, and whether it hears them one by one
 * (`RowChanged`) or a batch at a time (`RowsChanged`).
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
     * @param bool $batch Its __invoke takes RowsChanged
     */
    public function __construct(
        public string $table,
        public array $actions,
        public string $listener,
        public bool $batch = false,
    ) {}
}
