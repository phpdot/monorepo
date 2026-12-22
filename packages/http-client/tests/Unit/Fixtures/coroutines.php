<?php

declare(strict_types=1);

/**
 * Sends one call from each of many coroutines at once, as a Swoole worker serving that many requests does, with the
 * server's hooks on (native curl included). Run in its own process: a handle driven by two coroutines is a fatal
 * error that ends the process.
 *
 * Arguments: the test server's port, the mode (`package`: through HttpClient; `shared`: one client made once and
 * shared by every coroutine, the shape that crashed), the number of coroutines.
 * Prints JSON: the answers that came back, the client each coroutine used (by object id) and whether a coroutine
 * used the same client for its two calls. Every coroutine stays alive until all have answered, so no client is freed
 * and its object id given to another while the ids are compared.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\HttpClient\HttpClient;
use PHPdot\HttpClient\HttpClientConfig;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Runtime;
use Symfony\Component\HttpClient\HttpClient as SymfonyHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

$autoload = __DIR__;
while (!is_file($autoload . '/vendor/autoload.php') && dirname($autoload) !== $autoload) {
    $autoload = dirname($autoload);
}
require $autoload . '/vendor/autoload.php';

$port = (int) ($argv[1] ?? 0);
$mode = $argv[2] ?? 'package';
$count = (int) ($argv[3] ?? 50);

$factory = new ResponseFactory();
$package = new HttpClient(new HttpClientConfig(), $factory, $factory);
$shared = new Psr18Client(SymfonyHttpClient::create(), $factory, $factory);
$url = 'http://127.0.0.1:' . $port . '/';

/** The client the asking coroutine holds, read where the package keeps it. */
$held = static function () use ($package): null|int {
    $clients = Coroutine::getContext()[HttpClient::CONTEXT_KEY] ?? null;

    return $clients instanceof WeakMap && isset($clients[$package]) && is_object($clients[$package]) ? spl_object_id($clients[$package]) : null;
};

$result = ['answers' => 0, 'clients' => [], 'kept' => 0, 'outside' => null];

$result['outside'] = (string) $package->sendRequest($factory->createServerRequest('GET', $url))->getBody();

Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

Coroutine\run(static function () use ($count, $mode, $package, $shared, $factory, $url, $held, &$result): void {
    $done = new Channel($count);
    $leave = new Channel($count);

    for ($i = 0; $i < $count; $i++) {
        Coroutine::create(static function () use ($mode, $package, $shared, $factory, $url, $held, $done, $leave, &$result): void {
            $client = $mode === 'shared' ? $shared : $package;
            $first = (string) $client->sendRequest($factory->createServerRequest('GET', $url))->getBody();
            $held1 = $held();
            $second = (string) $client->sendRequest($factory->createServerRequest('GET', $url))->getBody();
            $held2 = $held();

            if ($first === 'pong' && $second === 'pong') {
                $result['answers']++;
            }

            if ($held1 !== null) {
                $result['clients'][] = $held1;
                $result['kept'] += $held1 === $held2 ? 1 : 0;
            }

            $done->push(true);
            $leave->pop();
        });
    }

    for ($i = 0; $i < $count; $i++) {
        $done->pop();
    }

    for ($i = 0; $i < $count; $i++) {
        $leave->push(true);
    }
});

echo json_encode($result, JSON_THROW_ON_ERROR);
