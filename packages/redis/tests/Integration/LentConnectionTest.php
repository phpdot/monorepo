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
            self::assertTrue($client->setex(self::key('a'), 10, 'yes'));
            self::assertSame(0, $one->lentOut);
            self::assertSame('yes', $client->get(self::key('a')));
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
                $client->get(self::key('session'));
                Coroutine::sleep(0.02);
                $held = $other->pop(0.4);
                $answers->push($held !== false);
                $other->push($held);
            });
            Coroutine::create(static function () use ($one, $other, $answers): void {
                $held = $other->pop(0.4);
                Coroutine::sleep(0.05);
                $answers->push($one->lent->getClient()->get(self::key('room')) === false);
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
            $exchanged = static function (int $gets) use ($one, $client): int {
                $one->lent->together(static function (Redis $redis): void {
                    $redis->clearTransferredBytes();
                });

                for ($i = 0; $i < $gets; $i++) {
                    $client->get(self::key('a'));
                }

                return $one->lent->together(static fn(Redis $redis): int => self::exchanged($redis));
            };
            $own = new RedisConnection(OnePool::config());
            $own->connect();
            $own->getClient()->clearTransferredBytes();
            $own->getClient()->get(self::key('a'));
            $aGet = self::exchanged($own->getClient());
            $own->close();

            self::assertGreaterThan(0, $aGet);
            self::assertSame(20 * $aGet, $exchanged(20) - $exchanged(0));
        });
    }

    #[Test]
    public function aMultiAndAPipelineGoOutTogetherOnlyAtExec(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();

            foreach ([$client->multi(...), $client->pipeline(...), static fn(): mixed => $client->multi(Redis::PIPELINE)] as $open) {
                $client->del(self::key('n'));
                $open();
                $client->incr(self::key('n'));
                $client->incrBy(self::key('n'), 4);
                self::assertSame(0, $one->lentOut);
                self::assertSame([1, 5], $client->exec());
                self::assertSame('5', $client->get(self::key('n')));
            }

            $client->multi();
            $client->del(self::key('n'));
            $client->discard();
            self::assertSame('5', $client->get(self::key('n')));
            $client->del(self::key('n'));
        });
    }

    #[Test]
    public function aCursorAndADefaultLeftOutAreAsRedisHasThem(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $client->sAdd(self::key('scan:s'), 'only');
            self::assertSame('only', $client->sRandMember(self::key('scan:s')), 'a count written out would answer a list');
            $client->hSet(self::key('scan:h'), 'field', 'value');
            self::assertSame('field', $client->hRandField(self::key('scan:h')));

            $cursor = null;
            $found = [];

            do {
                $page = $client->scan($cursor, self::key('scan:?'), 1000);
                $found = [...$found, ...(is_array($page) ? $page : [])];
            } while ($cursor > 0);

            sort($found);
            self::assertSame([self::key('scan:h'), self::key('scan:s')], $found);
            $client->del([self::key('scan:s'), self::key('scan:h')]);
        });
    }

    #[Test]
    public function severalCommandsTogetherHaveOneConnectionAndLeaveItClean(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $client->set(self::key('w'), '1');

            $answer = $one->lent->together(static function (Redis $redis) use ($one): mixed {
                self::assertSame(1, $one->lentOut);
                $redis->watch(self::key('w'));
                $seen = $redis->get(self::key('w'));
                self::assertSame('1', $seen);

                return $redis->multi()->set(self::key('w'), $seen . '2')->exec();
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

            self::assertSame('12', $client->get(self::key('w')), 'the same database, no prefix, no serializer, no open MULTI');
            self::assertSame(1, $one->pool->stats()->createCount, 'cleaned, not replaced');
            $client->del(self::key('w'));
        });
    }

    #[Test]
    public function aWatchLeftBehindDoesNotFailTheNextOnesTransaction(): void
    {
        $this->inside(static function (OnePool $one): void {
            $one->lent->together(static fn(Redis $redis): mixed => $redis->watch(self::key('watched')));
            $other = new RedisConnection(OnePool::config());
            $other->connect();
            $other->getClient()->setex(self::key('watched'), 10, 'changed');
            $other->close();

            $client = $one->lent->getClient();
            $client->multi();
            $client->setex(self::key('mine'), 10, 'written');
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

            self::assertFalse($one->lent->getClient()->get(self::key('after')));
        });
    }

    #[Test]
    public function twoCoroutinesThatShareAClientAreBothAnswered(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $client->setex(self::key('shared'), 10, 'yes');
            $answers = new Channel(11);

            Coroutine::create(static function () use ($one, $answers): void {
                $answers->push($one->lent->together(static function (Redis $redis): mixed {
                    $redis->watch(self::key('shared'));
                    Coroutine::sleep(0.05);

                    return $redis->get(self::key('shared'));
                }));
            });

            foreach (range(1, 10) as $ignored) {
                Coroutine::create(static function () use ($client, $answers): void {
                    $answers->push($client->get(self::key('shared')));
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
                $client->get(self::key('cut'));
            } catch (Throwable) {
            }

            self::assertFalse($client->get(self::key('cut')), 'the one after it is answered');
            self::assertSame(0, $one->lentOut);
        });
    }

    #[Test]
    public function anErrorIsHeardByWhoeverCausedItAndNotByTheNext(): void
    {
        $this->inside(static function (OnePool $one): void {
            $mine = $one->lent->getClient();
            $next = RedisConnection::lent(OnePool::config(), $one->borrow(...), $one->giveBack(...), OnePool::who(...))->getClient();
            $mine->setex(self::key('word'), 10, 'word');
            self::assertFalse($mine->incr(self::key('word')));
            self::assertStringContainsString('not an integer', (string) $mine->getLastError());
            $next->get(self::key('word'));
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

    /**
     * The bytes a connection has sent and been answered with.
     */
    private static function exchanged(Redis $redis): int
    {
        $total = 0;
        $bytes = $redis->getTransferredBytes();
        array_walk_recursive($bytes, static function (int $some) use (&$total): void {
            $total += $some;
        });

        return $total;
    }

    /**
     * Its own in every run, since another may be using the same server.
     */
    private static function key(string $name): string
    {
        return 'phpdot:redis:lent:' . getmypid() . ':' . $name;
    }
}
