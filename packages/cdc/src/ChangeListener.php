<?php

declare(strict_types=1);

/**
 * One #[OnChange] on one class: whose changes it hears, which actions, and whether it hears
 * them in time, late, or both.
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
     * @param bool $inTime Its __invoke accepts RowChanged
     * @param bool $late Its __invoke accepts RowLate
     */
    public function __construct(
        public string $table,
        public array $actions,
        public string $listener,
        public bool $inTime,
        public bool $late,
    ) {}
}
