<?php

declare(strict_types=1);

namespace PHPdot\Redis\Tests\Integration;

use Closure;
use PHPdot\Redis\Exception\LentConnectionException;
use PHPdot\Redis\RedisConnection;
use PHPdot\Redis\Tests\Fixtures\OnePool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

use function Swoole\Coroutine\run;

use Throwable;

#[Group('integration')]
final class LentConnectionTest extends TestCase
{
    private const string KEY = 'phpdot:redis:lent:';

    protected function setUp(): void
    {
        $connection = new RedisConnection(OnePool::config());

        try {
            $connection->connect();
        } catch (Throwable $down) {
            self::markTestSkipped('Redis is not there: ' . $down->getMessage());
        }

        $connection->close();
    }

    #[Test]
    public function nothingIsHeldBetweenTwoCommandsAndTheClientMayBeKept(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            self::assertTrue($client->setex(self::KEY . 'a', 10, 'yes'));
            self::assertSame(0, $one->lentOut);
            self::assertSame('yes', $client->get(self::KEY . 'a'));
            self::assertSame($client, $one->lent->getClient());
            self::assertTrue($one->lent->isConnected());
            self::assertTrue($one->lent->ping());
            self::assertSame(0, $one->lentOut);
            self::assertSame(1, $one->pool->stats()->createCount);
        });
    }

    /**
     * What stopped a server for three seconds at a time: one takes Redis and then waits for the other pool, one takes
     * the other pool and then waits for Redis.
     */
    #[Test]
    public function oneThatKeepsItsClientWhileItWaitsStopsNobody(): void
    {
        $this->inside(static function (OnePool $one): void {
            $other = new Channel(1);
            $other->push('the only database connection');
            $answers = new Channel(2);

            Coroutine::create(static function () use ($one, $other, $answers): void {
                $client = $one->lent->getClient();
                $client->get(self::KEY . 'session');
                Coroutine::sleep(0.02);
                $held = $other->pop(0.4);
                $answers->push($held !== false);
                $other->push($held);
            });
            Coroutine::create(static function () use ($one, $other, $answers): void {
                $held = $other->pop(0.4);
                Coroutine::sleep(0.05);
                $answers->push($one->lent->getClient()->get(self::KEY . 'room') === false);
                $other->push($held);
            });

            self::assertTrue($answers->pop());
            self::assertTrue($answers->pop());
            self::assertSame(0, $one->pool->stats()->timeoutCount);
        });
    }

    #[Test]
    public function aPlainCommandIsGivenBackWithoutAskingTheServerAnything(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $client->get(self::KEY . 'warm');
            $before = self::commandsServed();

            foreach (range(1, 20) as $ignored) {
                $client->get(self::KEY . 'a');
            }

            self::assertSame(20, self::commandsServed() - $before - 1, 'one round trip for each command, and the count itself');
        });
    }

    #[Test]
    public function aMultiAndAPipelineGoOutTogetherOnlyAtExec(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();

            foreach ([$client->multi(...), $client->pipeline(...), static fn(): mixed => $client->multi(Redis::PIPELINE)] as $open) {
                $client->del(self::KEY . 'n');
                $open();
                $client->incr(self::KEY . 'n');
                $client->incrBy(self::KEY . 'n', 4);
                self::assertSame(0, $one->lentOut);
                self::assertSame([1, 5], $client->exec());
                self::assertSame('5', $client->get(self::KEY . 'n'));
            }

            $client->multi();
            $client->del(self::KEY . 'n');
            $client->discard();
            self::assertSame('5', $client->get(self::KEY . 'n'));
            $client->del(self::KEY . 'n');
        });
    }

    #[Test]
    public function aCursorAndADefaultLeftOutAreAsRedisHasThem(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $client->sAdd(self::KEY . 'scan:s', 'only');
            self::assertSame('only', $client->sRandMember(self::KEY . 'scan:s'), 'a count written out would answer a list');
            $client->hSet(self::KEY . 'scan:h', 'field', 'value');
            self::assertSame('field', $client->hRandField(self::KEY . 'scan:h'));

            $cursor = null;
            $found = [];

            do {
                $page = $client->scan($cursor, self::KEY . 'scan:?', 1000);
                $found = [...$found, ...(is_array($page) ? $page : [])];
            } while ($cursor > 0);

            sort($found);
            self::assertSame([self::KEY . 'scan:h', self::KEY . 'scan:s'], $found);
            $client->del([self::KEY . 'scan:s', self::KEY . 'scan:h']);
        });
    }

    #[Test]
    public function severalCommandsTogetherHaveOneConnectionAndLeaveItClean(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $client->set(self::KEY . 'w', '1');

            $answer = $one->lent->together(static function (Redis $redis) use ($one): mixed {
                self::assertSame(1, $one->lentOut);
                $redis->watch(self::KEY . 'w');
                $seen = $redis->get(self::KEY . 'w');
                self::assertSame('1', $seen);

                return $redis->multi()->set(self::KEY . 'w', $seen . '2')->exec();
            });
            self::assertSame([true], $answer);
            self::assertSame(0, $one->lentOut);

            $one->lent->together(static function (Redis $redis): void {
                $redis->select(1);
                $redis->setOption(Redis::OPT_PREFIX, 'mine:');
                $redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
                $redis->watch('mine');
                $redis->multi();
                $redis->set('left', 'open');
            });

            self::assertSame('12', $client->get(self::KEY . 'w'), 'the same database, no prefix, no serializer, no open MULTI');
            self::assertSame(1, $one->pool->stats()->createCount, 'cleaned, not replaced');
            $client->del(self::KEY . 'w');
        });
    }

    #[Test]
    public function aWatchLeftBehindDoesNotFailTheNextOnesTransaction(): void
    {
        $this->inside(static function (OnePool $one): void {
            $one->lent->together(static fn(Redis $redis): mixed => $redis->watch(self::KEY . 'watched'));
            $other = new RedisConnection(OnePool::config());
            $other->connect();
            $other->getClient()->setex(self::KEY . 'watched', 10, 'changed');
            $other->close();

            $client = $one->lent->getClient();
            $client->multi();
            $client->setex(self::KEY . 'mine', 10, 'written');
            self::assertSame([true], $client->exec());
        });
    }

    #[Test]
    public function insideTogetherNoSecondConnectionIsAskedFor(): void
    {
        $this->inside(static function (OnePool $one): void {
            foreach ([static fn(): mixed => $one->lent->getClient()->get('a'), static fn(): mixed => $one->lent->together(static fn(): null => null)] as $second) {
                try {
                    $one->lent->together(static fn(): mixed => $second());
                    self::fail('it asked for a second connection');
                } catch (LentConnectionException $refused) {
                    self::assertStringContainsString('Inside RedisConnection::together()', $refused->getMessage());
                }

                self::assertSame(0, $one->lentOut);
            }

            self::assertFalse($one->lent->getClient()->get(self::KEY . 'after'));
        });
    }

    #[Test]
    public function twoCoroutinesThatShareAClientAreBothAnswered(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $client->setex(self::KEY . 'shared', 10, 'yes');
            $answers = new Channel(11);

            Coroutine::create(static function () use ($one, $answers): void {
                $answers->push($one->lent->together(static function (Redis $redis): mixed {
                    $redis->watch(self::KEY . 'shared');
                    Coroutine::sleep(0.05);

                    return $redis->get(self::KEY . 'shared');
                }));
            });

            foreach (range(1, 10) as $ignored) {
                Coroutine::create(static function () use ($client, $answers): void {
                    $answers->push($client->get(self::KEY . 'shared'));
                });
            }

            foreach (range(1, 11) as $ignored) {
                self::assertSame('yes', $answers->pop(1.0));
            }
        }, 2);
    }

    #[Test]
    public function whatThrowsGivesItsConnectionBackAndOneCutOffIsNotUsedAgain(): void
    {
        $this->inside(static function (OnePool $one): void {
            try {
                $one->lent->together(static function () use ($one): void {
                    if ($one->lentOut === 1) {
                        throw new RuntimeException('mine');
                    }
                });
                self::fail('what it threw was kept');
            } catch (RuntimeException $mine) {
                self::assertSame('mine', $mine->getMessage());
            }

            self::assertSame(0, $one->lentOut);
            $client = $one->lent->getClient();
            self::assertSame([1, 0], [$one->pool->stats()->createCount, $one->pool->stats()->closeCount]);

            $killer = new RedisConnection(OnePool::config());
            $killer->connect();
            $id = $one->lent->together(static fn(Redis $redis): mixed => $redis->client('id'));
            $killer->getClient()->client('kill', 'id', (string) (is_int($id) ? $id : 0));
            $killer->close();

            try {
                $client->get(self::KEY . 'cut');
            } catch (Throwable) {
            }

            self::assertFalse($client->get(self::KEY . 'cut'), 'the one after it is answered');
            self::assertSame(0, $one->lentOut);
        });
    }

    #[Test]
    public function anErrorIsHeardByWhoeverCausedItAndNotByTheNext(): void
    {
        $this->inside(static function (OnePool $one): void {
            $mine = $one->lent->getClient();
            $next = RedisConnection::lent(OnePool::config(), $one->borrow(...), $one->giveBack(...), OnePool::who(...))->getClient();
            $mine->setex(self::KEY . 'word', 10, 'word');
            self::assertFalse($mine->incr(self::KEY . 'word'));
            self::assertStringContainsString('not an integer', (string) $mine->getLastError());
            $next->get(self::KEY . 'word');
            self::assertNull($next->getLastError());
            self::assertTrue($mine->clearLastError());
            self::assertNull($mine->getLastError());
        });
    }

    /**
     * @param Closure(OnePool): void $work
     */
    private function inside(Closure $work, int $connections = 1): void
    {
        $failed = null;

        run(static function () use ($work, $connections, &$failed): void {
            try {
                $work(new OnePool($connections));
            } catch (Throwable $thrown) {
                $failed = $thrown;
            }
        });

        if ($failed instanceof Throwable) {
            throw $failed;
        }
    }

    private static function commandsServed(): int
    {
        $connection = new RedisConnection(OnePool::config());
        $connection->connect();
        $info = $connection->getClient()->info('commandstats');
        $connection->close();
        $get = is_array($info) ? ($info['cmdstat_get'] ?? null) : null;
        $others = 0;

        foreach (['cmdstat_get', 'cmdstat_select', 'cmdstat_discard', 'cmdstat_unwatch', 'cmdstat_ping'] as $name) {
            $line = is_array($info) ? ($info[$name] ?? '') : '';
            $others += is_string($line) && preg_match('/calls=(\d+)/', $line, $found) === 1 ? (int) $found[1] : 0;
        }

        return $get === null ? 0 : $others;
    }
}
