<?php

declare(strict_types=1);

/**
 * Marks a class as a listener of one table's changes. The drain hands it only that table's
 * changes, and only the named actions.
 *
 * What the listener hears is decided by what its __invoke accepts: RowChanged for changes told
 * in time, RowLate for changes that came too late to be told as they were, or both.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class OnChange
{
    /**
     * @param string $table schema.table
     * @param list<string> $actions Any of insert, update, delete
     */
    public function __construct(
        public string $table,
        public array $actions = ['insert', 'update', 'delete'],
    ) {}
}
