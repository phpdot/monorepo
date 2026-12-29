<?php

declare(strict_types=1);

/**
 * A running server's numbers, read back from a real Redis; and a Redis that takes the connection and never answers.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Tests\Integration;

use PHPdot\Server\Numbers\NumbersKept;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Redis;

#[Group('integration')]
final class NumbersTest extends ServerTestCase
{
    use WebSocketClientTrait;

    /**
     * @var resource|null
     */
    private $silent = null;

    private Redis $redis;

    protected function runnerScript(): string
    {
        return __DIR__ . '/Fixtures/server_numbers_runner.php';
    }

    protected function setUp(): void
    {
        $asked = getenv('REDIS_PORT');
        $port = $asked === false || $asked === '' ? 6380 : (int) $asked;
        $this->redis = new Redis();

        if (@$this->redis->connect('127.0.0.1', $port, 0.5) === false) {
            self::markTestSkipped("compose redis not reachable on {$port}.");
        }

        if (str_contains($this->name(), 'NeverAnswers')) {
            $silent = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($silent);
            $this->silent = $silent;
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($silent, false), ':'), 1);
        }

        putenv('NUMBERS_REDIS_PORT=' . $port);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('NUMBERS_REDIS_PORT');

        if (is_resource($this->silent)) {
            fclose($this->silent);
        }

        foreach ((array) $this->redis->keys(NumbersKept::KEY_PREFIX . '*') as $key) {
            if (!is_string($key)) {
                continue;
            }

            if (str_ends_with($key, ':' . $this->node())) {
                $this->redis->del($key);
            } elseif (substr_count($key, ':') === 2) {
                $this->redis->srem($key, '0 ' . $this->node(), '1 ' . $this->node());
            }
        }
    }

    #[Test]
    public function everyWorkerSaysWhatItAnsweredWhatFailedAndHowLateItsClockWas(): void
    {
        $began = time();
        $socket = $this->openWebSocket($this->port);

        foreach (['/', '/', '/bad', '/throws', '/busy'] as $path) {
            $this->rawRequest("GET {$path} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        }

        $this->waitForTwoMoreRounds();
        $kept = NumbersKept::between($this->redis, $began, time() + 1);
        fclose($socket);

        $workers = [];
        $said = ['answered' => 0, 'failed' => 0, 'slowest' => 0.0, 'clock_late' => 0.0, 'processor' => 0.0, 'open' => 0];

        foreach ($kept as ['node' => $node, 'worker' => $worker, 'rounds' => $rounds]) {
            if ($node !== $this->node()) {
                continue;
            }

            $workers[] = $worker;

            foreach ($rounds as $round) {
                self::assertGreaterThan(0, $round['memory']);
                $request = $round['request'];
                $sockets = $round['sockets'];
                self::assertIsArray($request);
                self::assertIsArray($sockets);
                $said['answered'] += $this->number($request, 'answered');
                $said['failed'] += $this->number($request, 'failed');
                $said['slowest'] = max($said['slowest'], $this->number($request, 'slowest'));
                $said['clock_late'] = max($said['clock_late'], $this->number($round, 'clock_late'));
                $said['processor'] += $this->number($round, 'processor') * $this->number($round, 'seconds');
                $said['open'] = max($said['open'], $this->number($sockets, 'open'));
            }
        }

        self::assertSame([0, 1], $workers);
        self::assertGreaterThanOrEqual(3.0, $said['answered']);
        self::assertSame(2.0, $said['failed']);
        self::assertGreaterThan(0.29, $said['slowest']);
        self::assertGreaterThan(0.15, $said['clock_late']);
        self::assertGreaterThan(0.29, $said['processor']);
        self::assertSame(1.0, $said['open']);
    }

    #[Test]
    public function aRequestIsNamedByTheShapeOfItsPathSoNothingItCarriesIsKept(): void
    {
        $began = time();
        $secret = 'Zn_MTPNV1j5RGf9Woccc95s6YRTGXHo6NzddiwuwJgE';
        $this->rawRequest("GET /reset-password/{$secret}?code={$secret} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        $this->waitForTwoMoreRounds();
        $said = [];

        foreach (NumbersKept::between($this->redis, $began, time() + 1) as ['node' => $node, 'rounds' => $rounds]) {
            foreach ($node === $this->node() ? $rounds : [] as $round) {
                self::assertStringNotContainsString($secret, json_encode($round, JSON_THROW_ON_ERROR));
                self::assertIsArray($round['request']);
                $said[] = $round['request']['slowest_what'];
            }
        }

        self::assertContains('GET /reset-password/{}', $said);
    }

    /**
     * @param array<array-key, mixed> $of
     */
    private function number(array $of, string $name): float
    {
        self::assertIsNumeric($of[$name] ?? null);

        return (float) $of[$name];
    }

    /**
     * The round under way may have been counted before the last request ended; the one after it was not.
     */
    private function waitForTwoMoreRounds(): void
    {
        $kept = function (): array {
            $rounds = [0, 0];

            foreach (NumbersKept::between($this->redis, time() - 60, time() + 1) as ['node' => $node, 'worker' => $worker, 'rounds' => $all]) {
                if ($node === $this->node()) {
                    $rounds[$worker] = count($all);
                }
            }

            return $rounds;
        };
        $before = $kept();
        $deadline = microtime(true) + 5.0;

        do {
            usleep(20_000);
            [$first, $second] = $kept();
        } while (($first < $before[0] + 2 || $second < $before[1] + 2) && microtime(true) < $deadline);
    }

    private function node(): string
    {
        return gethostname() . ':' . $this->port;
    }

    /**
     * A key whose end every write pushes on never ends.
     */
    #[Test]
    public function aKeyEndsADayAfterItsHourHoweverOftenItIsWritten(): void
    {
        NumbersKept::keep($this->redis, $this->node(), 0, ['at' => 1], time());
        $key = NumbersKept::KEY_PREFIX . intdiv(time(), 3600) . ':0:' . $this->node();
        $first = $this->redis->expiretime($key);
        usleep(1_100_000);
        NumbersKept::keep($this->redis, $this->node(), 0, ['at' => 2], time());

        self::assertSame($first, $this->redis->expiretime($key));
        self::assertSame((intdiv(time(), 3600) + 25) * 3600, $first);
    }

    #[Test]
    public function aRedisThatNeverAnswersIsNoticedByNoRequestAndHoldsNoExit(): void
    {
        self::assertIsResource($this->silent);
        $unanswered = [stream_socket_accept($this->silent, 5.0), stream_socket_accept($this->silent, 5.0)];
        self::assertNotContains(false, $unanswered, 'a worker never began its round');
        $began = microtime(true);
        self::assertStringContainsString('200', $this->statusLine($this->rawRequest("GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")));
        self::assertLessThan(0.2, microtime(true) - $began);

        posix_kill(proc_get_status($this->runner())['pid'], SIGTERM);
        $deadline = microtime(true) + 2.5;

        while (microtime(true) < $deadline && proc_get_status($this->runner())['running']) {
            usleep(20_000);
        }

        self::assertLessThan($deadline, microtime(true), 'a round Redis does not answer holds the exiting worker');
    }
}
