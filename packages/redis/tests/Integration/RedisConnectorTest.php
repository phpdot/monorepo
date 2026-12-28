<?php

declare(strict_types=1);

namespace PHPdot\Redis\Tests\Integration;

use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPdot\Redis\Config\RedisConfig;
use PHPdot\Redis\RedisConnection;
use PHPdot\Redis\RedisConnector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A connection the pool takes back loses the MULTI and the SELECT its borrower left, whatever validateOnReturn says.
 */
#[Group('integration')]
final class RedisConnectorTest extends TestCase
{
    private static function key(): string
    {
        return 'phpdot_connector_reset_test:' . getmypid();
    }

    protected function setUp(): void
    {
        try {
            $probe = new RedisConnection(new RedisConfig(host: self::host(), port: self::port(), timeout: 0.5, maxRetries: 0));
            $probe->connect();
            $probe->close();
        } catch (\Throwable $e) {
            self::markTestSkipped('Redis is not available: ' . $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function validation(): iterable
    {
        yield 'validateOnReturn on' => [true];
        yield 'validateOnReturn off' => [false];
    }

    #[Test]
    #[DataProvider('validation')]
    public function the_next_borrower_is_on_the_configured_database_with_no_transaction(bool $validateOnReturn): void
    {
        $seen = [];

        \Co\run(static function () use ($validateOnReturn, &$seen): void {
            $pool = new Pool(new RedisConnector(new RedisConfig(host: self::host(), port: self::port(), database: 2)), new PoolConfig(
                minConnections: 1,
                maxConnections: 1,
                heartbeatInterval: 0.0,
                maxIdleTime: 0.0,
                validateOnReturn: $validateOnReturn,
            ));

            $first = $pool->borrow();
            self::assertInstanceOf(RedisConnection::class, $first);
            $client = $first->getClient();
            $client->select(5);
            $client->multi();
            $client->set(self::key(), 'queued');
            $pool->release($first);

            $second = $pool->borrow();
            self::assertInstanceOf(RedisConnection::class, $second);
            $client = $second->getClient();
            $seen = [
                'same' => $second === $first,
                'database' => $client->getDBNum(),
                'set' => $client->set(self::key(), 'after'),
                'get' => $client->get(self::key()),
            ];
            $client->del(self::key());
            $client->select(5);
            $seen['queued'] = $client->exists(self::key());

            $pool->release($second);
            $pool->close();
        });

        self::assertSame(['same' => true, 'database' => 2, 'set' => true, 'get' => 'after', 'queued' => 0], $seen);
    }

    #[Test]
    public function reset_refuses_a_closed_connection(): void
    {
        $connector = new RedisConnector(new RedisConfig(host: self::host(), port: self::port()));
        $connection = $connector->connect();
        $connector->close($connection);

        self::assertFalse($connector->reset($connection));
    }

    private static function host(): string
    {
        $host = getenv('REDIS_HOST');

        return $host === false || $host === '' ? '127.0.0.1' : $host;
    }

    private static function port(): int
    {
        $port = getenv('REDIS_PORT');

        return $port === false || $port === '' ? 6379 : (int) $port;
    }
}
