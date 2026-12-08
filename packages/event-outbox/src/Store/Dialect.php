<?php

declare(strict_types=1);

/**
 * The SQL that differs between the supported databases: the database's own clock, and an
 * insert that leaves an existing row alone. Every time the store writes or compares comes from
 * here, so clocks that drift between application servers cannot break a lease.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Store;

use PHPdot\EventOutbox\Exception\UnsupportedDriverException;

final readonly class Dialect
{
    /**
     * @param string $driver mysql, pgsql or sqlite
     *
     * @throws UnsupportedDriverException
     */
    public function __construct(
        private string $driver,
    ) {
        if (!in_array($driver, ['mysql', 'pgsql', 'sqlite'], true)) {
            throw UnsupportedDriverException::forDriver($driver);
        }
    }

    /**
     * The current UTC time as sortable text.
     *
     * @return string
     */
    public function now(): string
    {
        return $this->shifted(0);
    }

    /**
     * The UTC time that many seconds from now (or ago, when negative) as sortable text.
     *
     * @param int $seconds
     *
     * @return string
     */
    public function shifted(int $seconds): string
    {
        return match ($this->driver) {
            'mysql' => sprintf('DATE_ADD(UTC_TIMESTAMP(6), INTERVAL %d SECOND)', $seconds),
            'pgsql' => sprintf("to_char((clock_timestamp() AT TIME ZONE 'utc') + make_interval(secs => %d), 'YYYY-MM-DD HH24:MI:SS.US')", $seconds),
            default => sprintf("strftime('%%Y-%%m-%%d %%H:%%M:%%f', 'now', '%+d seconds')", $seconds),
        };
    }

    /**
     * The clause that makes an insert leave a row with the same event and listener alone.
     *
     * @return string
     */
    public function keepExisting(): string
    {
        return $this->driver === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE event_id = event_id'
            : ' ON CONFLICT (event_id, listener) DO NOTHING';
    }

    /**
     * The catalog query that finds an index by table and name.
     *
     * @return string
     */
    public function indexLookup(): string
    {
        return match ($this->driver) {
            'mysql' => 'SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
            'pgsql' => 'SELECT 1 FROM pg_indexes WHERE tablename = ? AND indexname = ? LIMIT 1',
            default => "SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ? LIMIT 1",
        };
    }
}
