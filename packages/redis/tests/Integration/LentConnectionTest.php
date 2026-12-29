<?php

declare(strict_types=1);

namespace PHPdot\Redis\Tests\Integration;

use Closure;
use PHPdot\Redis\Exception\LentConnectionException;
use PHPdot\Redis\LentClient;
use PHPdot\Redis\RedisConnection;
use PHPdot\Redis\Tests\Fixtures\OnePool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use ReflectionMethod;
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
     * The client does not know of what a raw command did, so it is the server that is asked to forget it.
     */
    #[Test]
    public function whatARawCommandLeftBehindIsNotTheNextOnes(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $lefts = [
                static fn(): mixed => $client->rawcommand('MULTI'),
                static fn(): mixed => $client->client('setname', 'mine'),
                static fn(): mixed => $one->lent->together(static fn(Redis $redis): array => [$redis->rawcommand('MULTI'), $redis->rawcommand('SELECT', '1')]),
            ];

            foreach ($lefts as $left) {
                $left();
                self::assertTrue($client->setex(self::key('raw'), 10, 'written'));
                self::assertSame('written', $client->get(self::key('raw')));
                self::assertStringContainsString(' name= ', self::told($client));
            }

            self::assertSame(1, $one->pool->stats()->createCount, 'cleaned, not replaced');
        });
    }

    #[Test]
    public function everyOptionIsPutBack(): void
    {
        $this->inside(static function (OnePool $one): void {
            $options = [
                Redis::OPT_PREFIX => 'mine:', Redis::OPT_SERIALIZER => Redis::SERIALIZER_PHP, Redis::OPT_READ_TIMEOUT => 1.5, Redis::OPT_REPLY_LITERAL => true,
                Redis::OPT_NULL_MULTIBULK_AS_NULL => true, Redis::OPT_PACK_IGNORE_NUMBERS => true, Redis::OPT_TCP_KEEPALIVE => 1, Redis::OPT_MAX_RETRIES => 3,
                Redis::OPT_BACKOFF_ALGORITHM => Redis::BACKOFF_ALGORITHM_CONSTANT, Redis::OPT_BACKOFF_BASE => 7, Redis::OPT_BACKOFF_CAP => 9, Redis::OPT_SCAN => Redis::SCAN_PREFIX,
            ];
            $read = static fn(): mixed => $one->lent->together(static fn(Redis $redis): array => array_map($redis->getOption(...), array_keys($options)));
            $before = $read();
            self::assertSame(0.0, $before[2], 'opened with none, which is as long as PHP itself waits');
            $before[2] = (float) ini_get('default_socket_timeout');

            foreach ([Redis::SCAN_PREFIX, Redis::SCAN_RETRY] as $scan) {
                $one->lent->together(static function (Redis $redis) use ($options, $scan): void {
                    foreach ([...array_map(null, array_keys($options), $options), [Redis::OPT_SCAN, $scan]] as [$option, $value]) {
                        self::assertTrue($redis->setOption($option, $value));
                    }
                });
                self::assertSame($before, $read());
            }

            self::assertSame(1, $one->pool->stats()->createCount);
        });
    }

    /**
     * What waits for exec() is the coroutine's that opened it.
     */
    #[Test]
    public function aMultiIsNotAnotherCoroutinesThatSharesTheClient(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $client->setex(self::key('shared'), 10, 'yes');
            $answers = new Channel(1);
            $client->multi();
            $client->get(self::key('shared'));
            Coroutine::create(static function () use ($client, $answers): void {
                $answers->push([$client->getMode(), $client->get(self::key('shared')), $client->discard()]);
            });
            self::assertSame([Redis::ATOMIC, 'yes', false], $answers->pop(1.0));
            self::assertSame(['yes'], $client->exec());
        });
    }

    #[Test]
    public function aRefusedCommandAnswersAndItsConnectionStays(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            $client->setex(self::key('word'), 10, 'word');

            foreach ([0 => [static fn(): mixed => $client->pfadd(self::key('word'), ['a']), static fn(): mixed => $client->sAddArray(self::key('word'), ['a'])], '' => [static fn(): mixed => $client->zRandMember(self::key('word'))]] as $answer => $commands) {
                foreach ($commands as $command) {
                    self::assertSame($answer, $command());
                    self::assertStringContainsString('WRONGTYPE', (string) $client->getLastError());
                    $client->clearLastError();
                }
            }

            foreach (['bzPopMin', 'bzPopMax'] as $waits) {
                self::assertSame([], new ReflectionMethod($client, $waits)->invoke($client, self::key('none'), 0.1), 'a part of a second is a time too');
            }

            self::assertSame(1, $one->pool->stats()->createCount);
        });
    }

    /**
     * The commands ext-redis has from 6.4 on.
     */
    #[Test]
    #[RequiresPhpExtension('redis', '>= 6.4.0')]
    public function theCommandsOf64AnswerAndWaitForExecAsTheOthersDo(): void
    {
        $this->inside(static function (OnePool $one): void {
            $client = $one->lent->getClient();
            self::assertInstanceOf(LentClient::class, $client);
            [$word, $list, $other, $many, $few, $stream, $number] = array_map(self::key(...), ['64:word', '64:list', '64:other', '64:many', '64:few', '64:stream', '64:number']);
            $all = [$word, $list, $other, $many, $few, $stream, $number];
            $client->del($all);

            self::assertSame(1, $client->msetex([$word => 'abc', $other => 'gone'], ['EX' => 60]));
            self::assertSame($client->_digest('abc'), $client->digest($word));
            self::assertSame([1, 2, 7], $client->bitrangeintarray($word, 0, 0));
            self::assertSame(0, $client->delex($word, ['IFEQ' => 'another']));
            self::assertSame(1, $client->delex($other));
            self::assertSame(1, $client->bless('SET', $word, 'NO-EVICT'));
            self::assertNotSame([], $client->bless('GET', $word));
            self::assertSame([5, 5], $client->incrEx($number, 5, ['UBOUND' => 7]));
            self::assertSame([6, 1], $client->incrEx($number));

            $client->rPush($list, '1', '2', '3');
            self::assertSame(['1', '2'], $client->lmovem($list, $other, Redis::LEFT, Redis::RIGHT, ['COUNT' => [2, 'BULK']]));
            self::assertSame(['3'], $client->blmovem($list, $other, Redis::LEFT, Redis::RIGHT, 0.1));
            $client->sAdd($many, 'a', 'b', 'c');
            $client->sAdd($few, 'a');
            self::assertSame(2, $client->sdiffcard([$many, $few]));
            self::assertSame(2, $client->sunioncard([$many, $few], ['LIMIT' => 2]));

            $client->xadd($stream, '1-1', ['f' => 'v']);
            $client->xadd($stream, '1-2', ['f' => 'v']);
            $client->xgroup('CREATE', $stream, 'group', '0');
            $client->xreadgroup('group', 'consumer', [$stream => '>']);
            self::assertSame([1], $client->xackdel($stream, 'group', ['1-1'], 'DELREF'));
            self::assertSame([1, -1], $client->xdelex($stream, ['1-2', '9-9']));

            $client->multi();
            self::assertSame($client, $client->digest($word));
            self::assertSame($client, $client->sdiffcard([$many, $few]));
            self::assertSame($client, $client->incrEx($number));
            self::assertSame(0, $one->lentOut);
            $answers = $client->exec();
            self::assertSame([$client->_digest('abc'), 2, [7, 1]], $answers);
            self::assertSame(1, $one->pool->stats()->createCount);
            $client->del($all);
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
     * What the server says of the connection.
     */
    private static function told(Redis $redis): string
    {
        $said = $redis->rawcommand('CLIENT', 'INFO');

        return is_string($said) ? $said : '';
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
