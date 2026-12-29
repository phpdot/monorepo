<?php

declare(strict_types=1);

namespace PHPdot\Redis\Tests\Unit;

use Closure;
use PHPdot\Redis\Config\RedisConfig;
use PHPdot\Redis\Exception\LentConnectionException;
use PHPdot\Redis\LentClient;
use PHPdot\Redis\RedisConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use ReflectionClass;
use ReflectionMethod;

final class LentClientTest extends TestCase
{
    /**
     * A method left out would run on the object's own client, which is never connected.
     */
    #[Test]
    public function everyPublicMethodOfRedisIsItsOwn(): void
    {
        $left = [];

        foreach (new ReflectionClass(Redis::class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (new ReflectionMethod(LentClient::class, $method->name)->getDeclaringClass()->name !== LentClient::class) {
                $left[] = $method->name;
            }
        }

        self::assertSame([], $left);
    }

    /**
     * @param Closure(Redis): mixed $call
     */
    #[Test]
    #[DataProvider('aboutOneConnection')]
    public function whatIsAboutTheConnectionItselfIsRefusedAndNoneIsTakenForIt(string $name, Closure $call): void
    {
        $taken = 0;
        $lent = RedisConnection::lent(new RedisConfig(), static function () use (&$taken): RedisConnection {
            $taken++;

            return new RedisConnection(new RedisConfig());
        }, static function (): void {}, static fn(): null => null);

        try {
            $call($lent->getClient());
            self::fail($name . ' was not refused');
        } catch (LentConnectionException $refused) {
            self::assertStringContainsString("Redis::{$name}()", $refused->getMessage());
            self::assertStringContainsString('RedisConnection::together()', $refused->getMessage());
        }

        self::assertSame(0, $taken);
    }

    /**
     * @return iterable<string, array{string, Closure(Redis): mixed}>
     */
    public static function aboutOneConnection(): iterable
    {
        yield 'another database' => ['select', static fn(Redis $redis): mixed => $redis->select(1)];
        yield 'an option' => ['setOption', static fn(Redis $redis): mixed => $redis->setOption(Redis::OPT_PREFIX, 'x')];
        yield 'a watch' => ['watch', static fn(Redis $redis): mixed => $redis->watch('key')];
        yield 'the end of a watch' => ['unwatch', static fn(Redis $redis): mixed => $redis->unwatch()];
        yield 'who it is' => ['auth', static fn(Redis $redis): mixed => $redis->auth('nobody')];
        yield 'another server' => ['connect', static fn(Redis $redis): mixed => $redis->connect('127.0.0.1')];
        yield 'its end' => ['close', static fn(Redis $redis): mixed => $redis->close()];
        yield 'a subscription' => ['subscribe', static fn(Redis $redis): mixed => $redis->subscribe(['room'], static fn(): null => null)];
        yield 'the writes before it' => ['wait', static fn(Redis $redis): mixed => $redis->wait(1, 1)];
    }

    /**
     * @param Closure(LentClient): mixed $call
     */
    #[Test]
    #[DataProvider('livingOnOneConnection')]
    public function whatWouldLiveOnAfterItsConnectionIsRefused(string $name, Closure $call): void
    {
        $lent = RedisConnection::lent(new RedisConfig(), static fn(): RedisConnection => new RedisConnection(new RedisConfig()), static function (): void {}, static fn(): null => null);
        $client = $lent->getClient();
        self::assertInstanceOf(LentClient::class, $client);

        $this->expectException(LentConnectionException::class);
        $this->expectExceptionMessage("Redis::{$name}() is about one connection");
        $call($client);
    }

    /**
     * @return iterable<string, array{string, Closure(LentClient): mixed}>
     */
    public static function livingOnOneConnection(): iterable
    {
        yield 'a new connection in its place' => ['reconnect', static fn(LentClient $redis): mixed => $redis->reconnect()];
        yield 'a fieldset' => ['himport', static fn(LentClient $redis): mixed => $redis->himport('PREPARE', null, 'user', ['name'])];
        yield 'an iterator' => ['bless', static fn(LentClient $redis): mixed => $redis->bless('scan', null, 'NO-EVICT')];
    }

    #[Test]
    public function aMultiIsEndedOnceAndOpenedOnce(): void
    {
        $lent = RedisConnection::lent(new RedisConfig(), static fn(): RedisConnection => new RedisConnection(new RedisConfig()), static function (): void {}, static fn(): null => null);
        $client = $lent->getClient();

        self::assertSame(Redis::ATOMIC, $client->getMode());
        self::assertSame($client, $client->multi());
        self::assertSame(Redis::MULTI, $client->getMode());
        self::assertSame($client, $client->set('a', 'b'));
        self::assertTrue($client->discard());
        self::assertFalse($client->discard());
        self::assertSame(Redis::ATOMIC, $client->getMode());

        $this->expectException(LentConnectionException::class);
        $client->exec();
    }

    #[Test]
    public function aCommandWhoseAnswerIsNeededAtOnceCannotWaitForExec(): void
    {
        $lent = RedisConnection::lent(new RedisConfig(), static fn(): RedisConnection => new RedisConnection(new RedisConfig()), static function (): void {}, static fn(): null => null);
        $client = $lent->getClient();
        $client->pipeline();

        $this->expectException(LentConnectionException::class);
        $this->expectExceptionMessage('Redis::scan() cannot wait in a MULTI');
        $cursor = null;
        $client->scan($cursor);
    }
}
