<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\MongoDB\Tests\Integration;

use PHPdot\MongoDB\Database\Database;
use PHPdot\MongoDB\MongoConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

use function Swoole\Coroutine\run;

use Swoole\Runtime;

/**
 * Why the package keeps one client per worker and no pool: libmongoc opens its own sockets, which Swoole's hooks do
 * not reach, so a call stops the whole worker. A pool of clients would buy no concurrency.
 */
#[Group('integration')]
final class SwooleBlockingTest extends TestCase
{
    use RequiresMongo;

    #[Test]
    public function aMongoCallStopsEveryOtherCoroutineOfTheWorker(): void
    {
        $this->skipUnlessMongoAvailable();

        $connection = new MongoConnection(self::mongoTestConfig());
        $connection->connect();
        $database = new Database($connection);
        $database->collection('blocking_test')->insertOne(['a' => 1]);

        $ticksDuringTheCall = -1;
        $ticksDuringASleep = -1;
        $callMs = 0.0;

        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

        try {
            run(static function () use ($database, &$ticksDuringTheCall, &$ticksDuringASleep, &$callMs): void {
                $ticks = 0;
                $done = new Channel(1);

                Coroutine::create(static function () use (&$ticks, $done): void {
                    while ($done->pop(0.01) === false) {
                        ++$ticks;
                    }
                });

                $before = $ticks;
                usleep(300_000);
                $ticksDuringASleep = $ticks - $before;

                $before = $ticks;
                $started = microtime(true);
                $database->collection('blocking_test')->find()->filter(['$where' => 'sleep(300) || true'])->first();
                $callMs = (microtime(true) - $started) * 1000;
                $ticksDuringTheCall = $ticks - $before;
                $done->push(true);
            });
        } finally {
            Runtime::enableCoroutine(0);
            $database->dropCollection('blocking_test');
            $connection->close();
        }

        self::assertGreaterThan(20, $ticksDuringASleep, 'a hooked wait of 300 ms lets the ticker run');
        self::assertGreaterThanOrEqual(290.0, $callMs, 'the server held the call for 300 ms');
        self::assertSame(0, $ticksDuringTheCall, 'a coroutine that wakes every 10 ms never ran while the call waited');
    }
}
