<?php

declare(strict_types=1);

/**
 * How publications are kept and paced: the table, the relay's batch and pause, how long a
 * claim and a run may be held, and how long a failed listener waits before each new attempt.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Config;

use PHPdot\Container\Attribute\Config;
use PHPdot\EventOutbox\Exception\InvalidConfigurationException;

#[Config('event-outbox')]
final readonly class EventOutboxConfig
{
    /**
     * The stores a project chooses by name.
     */
    public const array STORES = ['database', 'memory'];

    /**
     * @param string $table The publications table
     * @param int $relayBatch How many publications one relay pass claims
     * @param int $relayIntervalMs The relay's pause between passes, in milliseconds
     * @param int $queuedLeaseSeconds How long a queued publication waits for a worker before it is queued again
     * @param int $processingLeaseSeconds How long a worker may run a listener before the run is taken as lost
     * @param list<int> $backoffSeconds The wait before each new attempt; the last value repeats
     * @param string $store Where publications are kept: database (in the caller's transaction) or memory (tests)
     * @param string|null $connection The database connection the database store writes on; null for the default
     * @param int $pruneDays How many days completed publications are kept before events:prune deletes them
     */
    public function __construct(
        public string $table = 'event_publications',
        public int $relayBatch = 100,
        public int $relayIntervalMs = 1000,
        public int $queuedLeaseSeconds = 60,
        public int $processingLeaseSeconds = 300,
        public array $backoffSeconds = [60, 300, 1800, 7200, 43200],
        public string $store = 'database',
        public string|null $connection = null,
        public int $pruneDays = 30,
    ) {
        if (!in_array($store, self::STORES, true)) {
            throw InvalidConfigurationException::forField('store', 'it must be one of ' . implode(', ', self::STORES) . ", \"{$store}\" given");
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D', $table) !== 1) {
            throw InvalidConfigurationException::forField('table', 'it must be a plain table name, optionally with a schema');
        }

        foreach (['relayBatch' => $relayBatch, 'relayIntervalMs' => $relayIntervalMs, 'queuedLeaseSeconds' => $queuedLeaseSeconds, 'processingLeaseSeconds' => $processingLeaseSeconds] as $field => $value) {
            if ($value < 1) {
                throw InvalidConfigurationException::forField($field, 'it must be at least 1');
            }
        }

        if ($pruneDays < 0) {
            throw InvalidConfigurationException::forField('pruneDays', 'it must be zero or more days');
        }

        if ($backoffSeconds === [] || min($backoffSeconds) < 0) {
            throw InvalidConfigurationException::forField('backoffSeconds', 'it must be a list of zero or more seconds, with at least one value');
        }
    }

    /**
     * The wait before the attempt that follows the given one.
     *
     * @param int $attempts How many attempts have been made
     *
     * @return int
     */
    public function backoffAfter(int $attempts): int
    {
        return $this->backoffSeconds[min(max($attempts, 1), count($this->backoffSeconds)) - 1];
    }
}
