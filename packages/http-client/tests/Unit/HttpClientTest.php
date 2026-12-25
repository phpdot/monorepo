<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpClient\Tests\Unit;

use InvalidArgumentException;
use PHPdot\Http\Factory\ResponseFactory;
use PHPdot\HttpClient\HttpClient;
use PHPdot\HttpClient\HttpClientConfig;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final class HttpClientTest extends TestCase
{
    #[Test]
    public function aCallIsAnsweredWithPhpdotsOwnMessages(): void
    {
        $folder = sys_get_temp_dir() . '/phpdot_http_client_' . uniqid();
        mkdir($folder);
        file_put_contents($folder . '/index.php', '<?php header("X-Seen: " . $_SERVER["REQUEST_METHOD"]); echo "pong";');
        $port = self::freePort();
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $folder], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);

        try {
            self::waitFor($port);
            $factory = new ResponseFactory();

            $response = self::client(new HttpClientConfig())->sendRequest($factory->createServerRequest('GET', 'http://127.0.0.1:' . $port . '/'));

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('GET', $response->getHeaderLine('X-Seen'));
            self::assertSame('pong', (string) $response->getBody());
        } finally {
            proc_terminate($server);
            proc_close($server);
            exec('rm -rf ' . escapeshellarg($folder));
        }
    }

    #[Test]
    public function aServiceThatNeverAnswersFailsWithinTheConfiguredTime(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $factory = new ResponseFactory();
        $started = microtime(true);

        try {
            self::client(new HttpClientConfig(connectTimeout: 1.0, idleTimeout: 0.3, maxDuration: 0.5))->sendRequest($factory->createServerRequest('GET', 'http://' . $address . '/'));
            self::fail('A silent service held the call with no limit.');
        } catch (ClientExceptionInterface) {
            self::assertLessThan(2.0, microtime(true) - $started);
        } finally {
            fclose($listener);
        }
    }

    #[Test]
    #[RequiresPhpExtension('swoole')]
    public function fiftyCoroutinesAtOnceEachDriveTheirOwnClientAndTheProcessLives(): void
    {
        $run = self::underCoroutines('package');

        self::assertSame(0, $run['exit'], $run['output']);
        $result = json_decode($run['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame(50, $result['answers'], 'Every coroutine got both its answers.');
        $clients = $result['clients'];
        self::assertIsArray($clients);
        self::assertContainsOnlyInt($clients);
        self::assertCount(50, $clients, 'Every coroutine held a client of its own.');
        self::assertCount(50, array_unique($clients), 'No client was held by two coroutines at once.');
        self::assertSame(50, $result['kept'], 'A coroutine keeps its client, and its connections, from one call to the next.');
        self::assertSame('pong', $result['outside'], 'Outside a coroutine the client answers as before.');
    }

    #[Test]
    #[RequiresPhpExtension('swoole')]
    public function oneCoroutineAfterAnotherTalksOverTheConnectionTheLastOneLeft(): void
    {
        $fixture = proc_open([PHP_BINARY, __DIR__ . '/Fixtures/kept.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $out);
        self::assertIsResource($fixture);
        $output = (string) stream_get_contents($out[1]) . (string) stream_get_contents($out[2]);
        fclose($out[1]);
        fclose($out[2]);

        self::assertSame(0, proc_close($fixture), $output);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame(11, $result['answers']);
        self::assertSame(1, $result['in_turn'], 'Ten coroutines in turn open one connection.');
        self::assertSame(2, $result['after_unread'], 'One whose response is still being read hands nothing on: the next opens its own.');
        self::assertSame(10, $result['late'], 'What a coroutine asks for as it ends goes by a client nobody else has.');
        self::assertSame(0, $result['opened_after'], 'And that one is handed on as well.');
    }

    #[Test]
    #[RequiresPhpExtension('swoole')]
    public function oneClientSharedByFiftyCoroutinesEndsTheProcess(): void
    {
        $run = self::underCoroutines('shared');

        self::assertNotSame(0, $run['exit'], 'The shape this package replaced must still fail here, or the test above proves nothing.');
        self::assertStringContainsString('cURL handle is currently executing in coroutine', $run['output']);
    }

    #[Test]
    public function aTimeoutOfZeroIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("'maxDuration' must be above zero");

        new HttpClientConfig(maxDuration: 0.0);
    }

    /**
     * Runs the coroutines fixture in its own process against a local server that answers each call after 5 ms: the
     * fixture's calls are all in flight at once while the server answers them in turn.
     *
     * @param 'package'|'shared' $mode
     *
     * @return array{exit: int, output: string}
     */
    private static function underCoroutines(string $mode): array
    {
        $folder = sys_get_temp_dir() . '/phpdot_http_client_' . uniqid();
        mkdir($folder);
        file_put_contents($folder . '/index.php', '<?php usleep(5000); echo "pong";');
        $port = self::freePort();
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $folder], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);

        try {
            self::waitFor($port);
            $fixture = proc_open([PHP_BINARY, __DIR__ . '/Fixtures/coroutines.php', (string) $port, $mode, '50'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $out);
            self::assertIsResource($fixture);
            $output = (string) stream_get_contents($out[1]) . (string) stream_get_contents($out[2]);
            fclose($out[1]);
            fclose($out[2]);

            return ['exit' => proc_close($fixture), 'output' => $output];
        } finally {
            proc_terminate($server);
            proc_close($server);
            exec('rm -rf ' . escapeshellarg($folder));
        }
    }

    private static function client(HttpClientConfig $config): HttpClient
    {
        $factory = new ResponseFactory();

        return new HttpClient($config, $factory, $factory);
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');

        if ($probe === false) {
            throw new RuntimeException('No free port.');
        }

        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($address, (int) strrpos($address, ':') + 1);
    }

    private static function waitFor(int $port): void
    {
        for ($try = 0; $try < 50; $try++) {
            $socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.1);

            if ($socket !== false) {
                fclose($socket);

                return;
            }

            usleep(50_000);
        }

        throw new RuntimeException("php -S did not start on port {$port}.");
    }
}
