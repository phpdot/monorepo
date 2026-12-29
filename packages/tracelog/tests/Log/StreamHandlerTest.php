<?php

declare(strict_types=1);

namespace PHPdot\TraceLog\Tests\Log;

use PHPdot\TraceLog\Log\Formatter\JsonFormatter;
use PHPdot\TraceLog\Log\Handler\StreamHandler;
use PHPdot\TraceLog\Log\LogLevel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StreamHandlerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/tracelog_stream_' . uniqid();
    }

    protected function tearDown(): void
    {
        $files = glob($this->tmpDir . '/*');
        if ($files !== false) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    #[Test]
    public function writesToFile(): void
    {
        $path = $this->tmpDir . '/test.log';
        $handler = new StreamHandler($path, new JsonFormatter(), LogLevel::DEBUG);

        $handler->handle([
            'timestamp' => '2026-04-02T12:00:00.000000+00:00',
            'level' => LogLevel::INFO,
            'level_name' => 'INFO',
            'message' => 'Test write',
            'channel' => 'app',
            'context' => [],
        ]);

        self::assertFileExists($path);
        $content = file_get_contents($path);
        self::assertIsString($content);
        self::assertStringContainsString('Test write', $content);
    }

    #[Test]
    public function createsDirectoryIfNeeded(): void
    {
        $path = $this->tmpDir . '/test.log';

        self::assertDirectoryDoesNotExist($this->tmpDir);

        $handler = new StreamHandler($path, new JsonFormatter(), LogLevel::DEBUG);
        $handler->handle([
            'timestamp' => '2026-04-02T12:00:00.000000+00:00',
            'level' => LogLevel::INFO,
            'level_name' => 'INFO',
            'message' => 'Dir creation test',
            'channel' => 'app',
            'context' => [],
        ]);

        self::assertDirectoryExists($this->tmpDir);
        self::assertFileExists($path);
    }

    #[Test]
    public function isHandlingRespectsMinLevel(): void
    {
        $handler = new StreamHandler('/dev/null', new JsonFormatter(), LogLevel::WARNING);

        self::assertFalse($handler->isHandling(LogLevel::DEBUG));
        self::assertFalse($handler->isHandling(LogLevel::INFO));
        self::assertTrue($handler->isHandling(LogLevel::WARNING));
        self::assertTrue($handler->isHandling(LogLevel::ERROR));
        self::assertTrue($handler->isHandling(LogLevel::EMERGENCY));
    }

    #[Test]
    public function silentOnPermissionError(): void
    {
        $this->expectNotToPerformAssertions();

        $handler = new StreamHandler('/proc/nonexistent/test.log', new JsonFormatter(), LogLevel::DEBUG);

        // Should not throw
        $handler->handle([
            'timestamp' => '2026-04-02T12:00:00.000000+00:00',
            'level' => LogLevel::INFO,
            'level_name' => 'INFO',
            'message' => 'Should not throw',
            'channel' => 'app',
            'context' => [],
        ]);
    }

    #[Test]
    public function doesNotWriteBelowMinLevel(): void
    {
        mkdir($this->tmpDir, 0o755, true);
        $path = $this->tmpDir . '/test.log';
        $handler = new StreamHandler($path, new JsonFormatter(), LogLevel::ERROR);

        $handler->handle([
            'timestamp' => '2026-04-02T12:00:00.000000+00:00',
            'level' => LogLevel::DEBUG,
            'level_name' => 'DEBUG',
            'message' => 'Should be ignored',
            'channel' => 'app',
            'context' => [],
        ]);

        self::assertFileDoesNotExist($path);
    }

    #[Test]
    public function aFileThatWasTurnedOverIsLeftAndANewOneBegun(): void
    {
        $path = $this->tmpDir . '/test.log';
        $handler = new StreamHandler($path, new JsonFormatter(), LogLevel::DEBUG);
        $handler->handle(self::record('first'));
        rename($path, $this->tmpDir . '/turned.log');
        $handler->handle(self::record('second'));
        $handler->handle(self::record('third'));

        self::assertStringContainsString('first', (string) file_get_contents($this->tmpDir . '/turned.log'));
        self::assertSame(1, substr_count((string) file_get_contents($this->tmpDir . '/turned.log'), "\n"));
        self::assertStringContainsString('second', (string) file_get_contents($path));
        self::assertSame(2, substr_count((string) file_get_contents($path), "\n"));

        unlink($path);
        $handler->handle(self::record('fourth'));
        self::assertStringContainsString('fourth', (string) file_get_contents($path));
    }

    #[Test]
    public function linesOfManyProcessesNeverMix(): void
    {
        mkdir($this->tmpDir, 0o755, true);
        $path = $this->tmpDir . '/test.log';
        $write = sprintf(
            'require %s; $h = new %s(%s, new %s()); for ($i = 0; $i < 300; $i++) { $h->handle(["level" => 200, "message" => str_repeat($argv[1], 9000)]); }',
            var_export((string) new \ReflectionClass(\Composer\Autoload\ClassLoader::class)->getFileName(), true) . '; require ' . var_export(dirname((string) new \ReflectionClass(\Composer\Autoload\ClassLoader::class)->getFileName(), 2) . '/autoload.php', true),
            StreamHandler::class,
            var_export($path, true),
            JsonFormatter::class,
        );
        $running = [];

        foreach (['a', 'b', 'c', 'd'] as $letter) {
            $process = proc_open([PHP_BINARY, '-r', $write, $letter], [], $pipes);
            self::assertIsResource($process);
            $running[] = $process;
        }

        foreach ($running as $process) {
            self::assertSame(0, proc_close($process));
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(1200, $lines);

        foreach ($lines as $line) {
            self::assertMatchesRegularExpression('/"message":"(a{9000}|b{9000}|c{9000}|d{9000})"/', $line);
        }
    }

    #[Test]
    public function aLineIsWrittenWithoutLettingAnotherCoroutineRun(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('ext-swoole is what hands files to threads.');
        }

        $path = $this->tmpDir . '/test.log';
        $handler = new StreamHandler($path, new JsonFormatter(), LogLevel::DEBUG);
        $order = [];
        $hooks = [];

        \Swoole\Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]);
        \Swoole\Coroutine\run(function () use ($handler, &$order, &$hooks): void {
            $hooks[] = \Swoole\Runtime::getHookFlags();
            \Swoole\Coroutine::create(static function () use ($handler, &$order): void {
                $handler->handle(self::record('one'));
                $handler->handle(self::record('two'));
                $order[] = 'written';
            });
            $order[] = 'next';
            $hooks[] = \Swoole\Runtime::getHookFlags();
        });

        self::assertSame(['written', 'next'], $order);
        self::assertSame($hooks[0], $hooks[1], 'the hooks are as they were');
        self::assertSame(2, substr_count((string) file_get_contents($path), "\n"));
    }

    /**
     * @return array<string, mixed>
     */
    private static function record(string $message): array
    {
        return ['timestamp' => '2026-04-02T12:00:00.000000+00:00', 'level' => LogLevel::INFO, 'level_name' => 'INFO', 'message' => $message, 'channel' => 'app', 'context' => []];
    }
}
