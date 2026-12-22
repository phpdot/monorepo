<?php

declare(strict_types=1);

/**
 * A row changed: the row after the change (its key, for a delete), and for an update the old
 * values of the columns it touched. Folded from several changes, it carries when the first of them
 * was committed: the old values are the row as it was just before that.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

final readonly class RowChanged
{
    /**
     * @param string $table schema.table
     * @param 'insert'|'update'|'delete' $action
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $changes Old values of the changed columns on an update, otherwise null
     * @param string $committed_at When the change was committed: ISO-8601 in UTC (To::instant), as every instant a DTO carries
     * @param string|null $first_committed_at When the oldest change folded into this one was committed; null for one change alone
     */
    public function __construct(
        public string $table,
        public string $action,
        public array $record,
        public array|null $changes,
        public string $committed_at,
        public string|null $first_committed_at = null,
    ) {}
}
