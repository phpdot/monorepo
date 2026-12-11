<?php

declare(strict_types=1);

/**
 * Skips a test case when no MongoDB server is reachable.
 *
 * The probe fails fast (500ms timeout, no retries) so an absent server skips
 * in well under a second instead of exhausting the client's reconnect backoff.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\MongoDB\Tests\Integration;

use PHPdot\MongoDB\Config\MongoConfig;
use PHPdot\MongoDB\MongoConnection;

trait RequiresMongo
{
    protected function skipUnlessMongoAvailable(): void
    {
        try {
            // 2s, not 500ms: the FIRST connect pays server discovery (SDAM), and
            // on a cold driver that alone can pass half a second — a probe that
            // tight skips the whole suite on machines where Mongo is fine.
            $probe = new MongoConnection(self::mongoTestConfig(timeoutMs: 2000, maxRetries: 0));
            $probe->connect();
            $probe->close();
        } catch (\Throwable $e) {
            self::markTestSkipped('MongoDB is not available: ' . $e->getMessage());
        }
    }

    protected static function mongoTestConfig(
        int $timeoutMs = 1000,
        int $maxRetries = 3,
        string $database = 'phpdot_test',
    ): MongoConfig {
        $host = getenv('MONGO_HOST');
        if ($host === false || $host === '') {
            $host = 'localhost';
        }
        $port = (int) getenv('MONGO_PORT');
        if ($port === 0) {
            $port = 27017;
        }

        return new MongoConfig(
            hosts: $host,
            port: $port,
            database: $database,
            timeoutMs: $timeoutMs,
            maxRetries: $maxRetries,
        );
    }
}
