<?php

declare(strict_types=1);

namespace PHPdot\Bun\Tests\Unit\Process;

use PHPdot\Bun\Process\BunProcess;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

/**
 * A child streamed from inside a Swoole coroutine, as every phpdot/console command runs: pcntl_signal()
 * is disabled there, so the signals go through Swoole's own listener, which is taken off again once the
 * child ends so the scheduler can end too.
 */
final class BunProcessTest extends TestCase
{
    public function testAChildStreamedInsideACoroutineRaisesNothingAndTheSchedulerEnds(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('Swoole is not loaded: no coroutine to run inside.');
        }

        $issues = [];
        $exit = null;
        set_error_handler(static function (int $level, string $message) use (&$issues): bool {
            $issues[] = $message;

            return true;
        });

        try {
            Coroutine\run(static function () use (&$exit): void {
                $exit = (new BunProcess())->passthrough('true');
            });
        } finally {
            restore_error_handler();
        }

        self::assertSame(0, $exit);
        self::assertSame([], $issues, 'pcntl_signal() is never called inside a coroutine');
    }

    public function testTwoChildrenStreamedAtOnceLeaveTheSchedulerFreeToEnd(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('Swoole is not loaded: no coroutine to run inside.');
        }

        $exits = [];
        Coroutine\run(static function () use (&$exits): void {
            $process = new BunProcess();
            Coroutine::create(static function () use ($process, &$exits): void {
                $exits['slow'] = $process->passthrough('sh', ['-c', 'sleep 0.3; exit 4']);
            });
            Coroutine::create(static function () use ($process, &$exits): void {
                $exits['quick'] = $process->passthrough('sh', ['-c', 'exit 5']);
            });
        });

        ksort($exits);
        self::assertSame(['quick' => 5, 'slow' => 4], $exits);
    }

    public function testAChildStreamedOutsideACoroutineRunsToItsEnd(): void
    {
        self::assertSame(3, (new BunProcess())->passthrough('sh', ['-c', 'exit 3']));
    }
}
