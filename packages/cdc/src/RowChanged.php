<?php

declare(strict_types=1);

/**
 * A row changed: the row after the change (its key, for a delete), and for an update the old
 * values of the columns it touched.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

use DateTimeImmutable;

final readonly class RowChanged
{
    /**
     * @param string $table schema.table
     * @param 'insert'|'update'|'delete' $action
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $changes Old values of the changed columns on an update, otherwise null
     * @param DateTimeImmutable $committed_at
     */
    public function __construct(
        public string $table,
        public string $action,
        public array $record,
        public array|null $changes,
        public DateTimeImmutable $committed_at,
    ) {}
}
