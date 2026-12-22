<?php

declare(strict_types=1);

/**
 * The changes of one table that arrived together, each row folded once, in commit order of each row's newest change:
 * what a listener whose `__invoke` takes this hears, once per batch, instead of each change in turn.
 *
 * A listener that tells people about a batch (one message for a folder that got a thousand files) needs the batch
 * whole: told row by row it can only repeat itself.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

final readonly class RowsChanged
{
    /**
     * @param string $table schema.table
     * @param list<RowChanged> $changes The table's changes, each row once
     */
    public function __construct(
        public string $table,
        public array $changes,
    ) {}
}
