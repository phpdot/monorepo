<?php

declare(strict_types=1);

/**
 * Two servers syncing at the same moment: a first session's insert of a
 * schedule is still open while a second process adds the same schedule. The
 * second must wait on the first, then make no row and not fail.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Tests\Support;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Scheduler\Schedule\Pattern;
use PHPdot\Scheduler\Schedule\ScheduleDefinition;
use PHPdot\Scheduler\Store\Columns;
use PHPdot\Scheduler\Store\RelationalStore;
use Symfony\Component\Process\Process;

trait AddsBesideARival
{
    /**
     * @return array{bool, bool, string} Whether the first made the row, whether the second was seen waiting on its lock
     *                                   before the first committed, and what the second answered: made, or left.
     */
    private function rivalAdds(): array
    {
        $first = $this->createConnection();
        $first->beginTransaction();
        $made = new RelationalStore($first, new RecordingTracer())->addDefinition(
            new ScheduleDefinition(id: 'nightly', command: 'dot reports:first', pattern: Pattern::cron('7 3 * * *')),
        );

        $second = new Process([PHP_BINARY, dirname(__DIR__) . '/Integration/adder-fixture.php', $this->connection->getDriverName()]);
        $second->setTimeout(30);
        $second->start();

        try {
            $deadline = microtime(true) + 15;

            while (!str_contains($second->getIncrementalErrorOutput(), 'ready') && microtime(true) < $deadline) {
                usleep(20000);
            }

            $waiting = false;

            while (!$waiting && $second->isRunning() && microtime(true) < $deadline) {
                usleep(20000);
                $waiting = $this->waitsOnALock();
            }

            $first->commit();
            $second->wait();
        } finally {
            $first->close();
        }

        self::assertTrue($second->isSuccessful(), $second->getErrorOutput());

        return [$made, $waiting, trim($second->getOutput())];
    }

    /**
     * Whether a session is blocked on a lock right now: the second server's insert waiting on the first's.
     */
    private function waitsOnALock(): bool
    {
        $row = $this->connection->selectOne($this->connection->getDriverName() === 'mysql'
            ? "SELECT count(*) AS waiting FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'"
            : "SELECT count(*) AS waiting FROM pg_stat_activity WHERE wait_event_type = 'Lock' AND query LIKE 'INSERT INTO scheduler_schedules%'");

        return $row !== null && Columns::int($row, 'waiting') > 0;
    }

    abstract protected function createConnection(): DatabaseConnection;
}
