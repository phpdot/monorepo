<?php

declare(strict_types=1);

/**
 * A pool of a few connections written down as it is used: how many were out at once, and what each was cleaned of.
 */

namespace PHPdot\Redis\Tests\Fixtures;

use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPdot\Redis\Config\RedisConfig;
use PHPdot\Redis\RedisConnection;
use PHPdot\Redis\RedisConnector;
use PHPUnit\Framework\Assert;
use Swoole\Coroutine;

final class OnePool
{
    public readonly Pool $pool;

    public readonly RedisConnection $lent;

    public int $lentOut = 0;

    public function __construct(int $connections = 1)
    {
        $config = self::config();
        $this->pool = new Pool(new RedisConnector($config), new PoolConfig(
            minConnections: 0,
            maxConnections: $connections,
            borrowTimeout: 0.5,
            idleCheckInterval: 0.0,
            validateOnBorrowAfterIdle: -1.0,
            validateOnReturn: false,
        ));
        $this->lent = RedisConnection::lent($config, $this->borrow(...), $this->giveBack(...), self::who(...));
    }

    public static function config(): RedisConfig
    {
        $host = getenv('REDIS_HOST');
        $port = getenv('REDIS_PORT');

        return new RedisConfig(host: is_string($host) && $host !== '' ? $host : '127.0.0.1', port: is_string($port) && $port !== '' ? (int) $port : 6379);
    }

    public static function who(): int
    {
        return Coroutine::getCid();
    }

    public function borrow(): RedisConnection
    {
        $connection = $this->pool->borrow();
        Assert::assertInstanceOf(RedisConnection::class, $connection);
        $this->lentOut++;

        return $connection;
    }

    public function giveBack(RedisConnection $connection): void
    {
        $this->lentOut--;
        $this->pool->release($connection);
    }
}
