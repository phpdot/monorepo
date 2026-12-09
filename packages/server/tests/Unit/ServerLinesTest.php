<?php

declare(strict_types=1);

/**
 * The server's own lines go through the tracer the container binds, asked for at the moment
 * they are written; only the last resort may fall back to stderr.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Tests\Unit;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Server\Config\ServerConfig;
use PHPdot\Server\Exception\ServerException;
use PHPdot\Server\Http\LastResort;
use PHPdot\Server\Listener\RecyclingNotice;
use PHPdot\Server\Server;
use PHPdot\Server\Tests\Support\RecordingTracer;
use PHPdot\Server\Tests\Support\Services;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ServerLinesTest extends TestCase
{
    private string $stderr = '';

    private string $before = '';

    protected function setUp(): void
    {
        $this->stderr = (string) tempnam(sys_get_temp_dir(), 'server-lines');
        $this->before = (string) ini_set('error_log', $this->stderr);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->before);
        unlink($this->stderr);
    }

    #[Test]
    public function anEscapedThrowableIsWrittenThroughTheTracerOnTheHttpChannel(): void
    {
        $tracer = new RecordingTracer();

        new LastResort(Services::traced($tracer))->record(new RuntimeException('the handler broke'));

        self::assertSame(['http', 'critical', 'server.unhandled'], [$tracer->logs[0]['channel'], $tracer->logs[0]['level'], $tracer->logs[0]['message']]);
        self::assertSame([RuntimeException::class, 'the handler broke'], [$tracer->logs[0]['context']['exception'], $tracer->logs[0]['context']['message']]);
        self::assertSame('', (string) file_get_contents($this->stderr), 'nothing goes to stderr while the tracer works');
    }

    #[Test]
    public function whenNoTracerIsBoundTheLastResortWritesToStderr(): void
    {
        new LastResort(Services::untraced())->record(new RuntimeException('the handler broke'));

        self::assertSame(['CRITICAL', 'server.unhandled', 'the handler broke'], $this->written());
    }

    #[Test]
    public function whenTheTracerItselfThrowsTheLastResortWritesToStderr(): void
    {
        $broken = $this->createStub(TracerInterface::class);
        $broken->method('channel')->willThrowException(new RuntimeException('the log disk is full'));

        new LastResort(Services::traced($broken))->record(new RuntimeException('the handler broke'));

        self::assertSame(['CRITICAL', 'server.unhandled', 'the handler broke'], $this->written());
    }

    #[Test]
    public function theServerAsksForItsTracerOnlyWhenItWritesAndRefusesToWriteWithoutOne(): void
    {
        $tracer = new RecordingTracer();

        self::assertSame($tracer, new Server(Services::traced($tracer), new ServerConfig(workerNum: 1))->tracer());

        $untraced = new Server(Services::untraced(), new ServerConfig(workerNum: 1));

        $this->expectException(ServerException::class);
        $this->expectExceptionMessage('bind one in the container');

        $untraced->tracer();
    }

    #[Test]
    public function recyclingTurnedOffIsSaidOnceByTheFirstWorker(): void
    {
        $tracer = new RecordingTracer();
        $server = new Server(Services::traced($tracer), new ServerConfig(workerNum: 2));
        $notice = new RecyclingNotice(['the handler speaks SSE/WS'], 30);

        $notice->onWorkerStart($server, 1);
        $notice->onWorkerStart($server, 0);

        self::assertCount(1, $tracer->logs);
        self::assertSame(['http', 'info', 'server.recycling_disabled'], [$tracer->logs[0]['channel'], $tracer->logs[0]['level'], $tracer->logs[0]['message']]);
        self::assertSame([['the handler speaks SSE/WS'], 0, 30], [$tracer->logs[0]['context']['reasons'], $tracer->logs[0]['context']['max_request'], $tracer->logs[0]['context']['max_wait_time']]);
    }

    /**
     * @return list<mixed>
     */
    private function written(): array
    {
        $record = json_decode((string) strstr((string) file_get_contents($this->stderr), '{'), true);

        self::assertIsArray($record);
        self::assertIsArray($record['context']);

        return [$record['level_name'], $record['message'], $record['context']['message']];
    }
}
