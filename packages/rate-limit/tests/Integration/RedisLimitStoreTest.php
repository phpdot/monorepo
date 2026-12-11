<?php

declare(strict_types=1);

/**
 * The Redis store against a real server: the scripts are what make it atomic, so they are run
 * for real. Skipped when no server answers.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Tests\Integration;

use PHPdot\RateLimit\Contract\LimitStoreInterface;
use PHPdot\RateLimit\Exception\RateLimitException;
use PHPdot\RateLimit\Store\RedisLimitStore;
use PHPdot\RateLimit\Tests\Support\ArrayContainer;
use PHPdot\RateLimit\Tests\Support\LimitStoreCases;
use PHPdot\Redis\Config\RedisConfig;
use PHPdot\Redis\RedisConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Throwable;

#[Group('integration')]
final class RedisLimitStoreTest extends TestCase
{
    use LimitStoreCases;

    private RedisConnection $redis;

    private string $key;

    protected function setUp(): void
    {
        $this->key = 'phpdot:rate-limit:test:' . bin2hex(random_bytes(6));
        $host = getenv('REDIS_HOST');
        $port = getenv('REDIS_PORT');
        $this->redis = new RedisConnection(new RedisConfig(host: is_string($host) && $host !== '' ? $host : '127.0.0.1', port: is_string($port) && $port !== '' ? (int) $port : 6379, timeout: 0.5, maxRetries: 0));

        try {
            $this->redis->connect();
        } catch (Throwable $unreachable) {
            self::markTestSkipped('Redis is not available: ' . $unreachable->getMessage());
        }
    }

    protected function tearDown(): void
    {
        if ($this->redis->isConnected()) {
            $this->redis->getClient()->del($this->key, $this->key . ':other');
            $this->redis->close();
        }
    }

    #[Test]
    public function aCounterLeftWithoutAnEndIsGivenOneByTheNextUse(): void
    {
        $this->redis->getClient()->set($this->key, 4);
        self::assertSame(-1, $this->redis->getClient()->ttl($this->key));

        self::assertSame(5, $this->store()->count($this->key, 60));

        self::assertGreaterThan(50, $this->redis->getClient()->ttl($this->key));
    }

    #[Test]
    public function takingBackKeepsTheWindowsEndInTheStore(): void
    {
        $store = $this->store();
        $store->count($this->key, 60);
        $store->uncount($this->key);

        self::assertSame('0', $this->redis->getClient()->get($this->key));
        self::assertGreaterThan(50, $this->redis->getClient()->ttl($this->key));

        $store->uncount($this->key);
        self::assertSame('0', $this->redis->getClient()->get($this->key));
    }

    #[Test]
    public function manyUsesAreAllCounted(): void
    {
        $store = $this->store();
        $counts = [];

        for ($i = 0; $i < 200; $i++) {
            $counts[] = $store->count($this->key, 60);
        }

        self::assertSame(range(1, 200), $counts);
    }

    #[Test]
    public function aContainerThatGivesSomethingElseIsAFailureNotAnAllowance(): void
    {
        $store = new RedisLimitStore(new ArrayContainer([RedisConnection::class => new stdClass()]));

        $this->expectException(RateLimitException::class);

        $store->count($this->key, 60);
    }

    protected function store(): LimitStoreInterface
    {
        return new RedisLimitStore(new ArrayContainer([RedisConnection::class => $this->redis]));
    }

    protected function key(): string
    {
        return $this->key;
    }
}
