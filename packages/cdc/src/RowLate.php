<?php

declare(strict_types=1);

/**
 * A row changed, but the change reached the drain too late to be told as it was: whatever it
 * said may have been overtaken. A listener that keeps somebody's view of a row holding a current
 * state — a total, a count — hears it, reads the row as it stands now, and tells that. Nobody
 * else hears it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

use DateTimeImmutable;

final readonly class RowLate
{
    /**
     * @param string $table schema.table
     * @param 'insert'|'update'|'delete' $action
     * @param array<string, mixed> $record
     * @param DateTimeImmutable $committed_at
     */
    public function __construct(
        public string $table,
        public string $action,
        public array $record,
        public DateTimeImmutable $committed_at,
    ) {}
}
