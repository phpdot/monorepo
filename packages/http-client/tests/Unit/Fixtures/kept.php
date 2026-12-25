<?php

declare(strict_types=1);

/**
 * Coroutines one after another, as a server's requests are, against a server that keeps its connections open and counts
 * them: every line it prints is what one test reads.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\HttpClient\HttpClient;
use PHPdot\HttpClient\HttpClientConfig;
use Swoole\Coroutine;
use Swoole\Coroutine\Server;
use Swoole\Coroutine\Server\Connection;
use Swoole\Coroutine\WaitGroup;
use Swoole\Runtime;

$autoload = __DIR__;
while (!is_file($autoload . '/vendor/autoload.php') && dirname($autoload) !== $autoload) {
    $autoload = dirname($autoload);
}
require $autoload . '/vendor/autoload.php';

Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

Coroutine\run(static function (): void {
    $opened = 0;
    $server = new Server('127.0.0.1', 0);
    $server->handle(static function (Connection $connection) use (&$opened): void {
        ++$opened;

        while (is_string($asked = $connection->recv()) && $asked !== '') {
            if (str_contains($asked, '/wait')) {
                Coroutine::sleep(0.05);
            }

            $connection->send(str_contains($asked, '/slow') ? "HTTP/1.1 200 OK\r\nContent-Length: 200000\r\n\r\nbegun" : "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\npong");
        }

        $connection->close();
    });
    Coroutine::create(static fn(): bool => $server->start());

    $factory = new ResponseFactory();
    $client = new HttpClient(new HttpClientConfig(connectTimeout: 1.0, idleTimeout: 1.0, maxDuration: 2.0), $factory, $factory);
    $ask = static fn(string $path): mixed => $client->sendRequest($factory->createServerRequest('GET', "http://127.0.0.1:{$server->port}{$path}"));
    $each = static function (int $times, Closure $work): void {
        for ($n = 0; $n < $times; ++$n) {
            $wait = new WaitGroup(1);
            Coroutine::create(static function () use ($wait, $work): void {
                /** The last asked for runs first: whatever the work leaves for its end is done before the next one begins. */
                Coroutine::defer(static fn() => $wait->done());
                $work();
            });
            $wait->wait();
        }
    };
    $answers = 0;

    $each(10, static function () use ($ask, &$answers): void {
        $answers += (string) $ask('/')->getBody() === 'pong' ? 1 : 0;
    });
    $inTurn = $opened;

    $held = null;
    $each(1, static function () use ($ask, &$held): void {
        $held = $ask('/slow');
    });
    $each(1, static function () use ($ask, &$answers): void {
        $answers += (string) $ask('/')->getBody() === 'pong' ? 1 : 0;
    });
    $afterUnread = $opened;
    $held = null;

    $late = 0;
    $each(5, static function () use ($ask, &$late): void {
        /** Asked for before the first call, so it runs after the client was handed on, while the next coroutine has it. */
        Coroutine::defer(static function () use ($ask, &$late): void {
            $both = new WaitGroup(1);
            Coroutine::create(static function () use ($ask, $both, &$late): void {
                $late += (string) $ask('/wait')->getBody() === 'pong' ? 1 : 0;
                $both->done();
            });
            $late += (string) $ask('/wait')->getBody() === 'pong' ? 1 : 0;
            $both->wait();
        });
        (string) $ask('/')->getBody();
    });
    $opened = 0;
    $each(10, static fn(): string => (string) $ask('/')->getBody());

    echo json_encode(['late' => $late, 'opened_after' => $opened, 'answers' => $answers, 'in_turn' => $inTurn, 'after_unread' => $afterUnread], JSON_THROW_ON_ERROR);
    $server->shutdown();
});
