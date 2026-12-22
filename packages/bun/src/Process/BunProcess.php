<?php

declare(strict_types=1);

/**
 * The single chokepoint for invoking an executable as a subprocess.
 *
 * Deliberately binary-agnostic: it knows how to run *an* executable with arguments, not how to
 * find the Bun binary. This keeps the subprocess layer free of any dependency on
 * {@see \PHPdot\Bun\Runtime\BinaryResolver} (which itself uses this class to probe `--version`),
 * so there is no circular dependency.
 *
 * Plain blocking I/O. Under Swoole with coroutine runtime hooks enabled, symfony/process'
 * proc_open is transparently made coroutine-aware; outside Swoole it runs as an ordinary
 * blocking subprocess.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Bun\Process;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use Swoole\Coroutine;
use Swoole\Process as SwooleProcess;
use Symfony\Component\Process\Process;

#[Singleton]
#[Binds(ProcessRunnerInterface::class)]
final class BunProcess implements ProcessRunnerInterface
{
    /**
     * The children streamed now inside coroutines of this process: the Swoole listeners stay on while
     * any runs, so the first child to end never takes them from another still running.
     *
     * @var array<int, Process>
     */
    private static array $forwarded = [];

    /**
     * Run an executable to completion and capture its output.
     *
     * @param list<string> $args
     */
    public function run(string $executable, array $args = [], null|string $cwd = null): ProcessResult
    {
        $process = new Process([$executable, ...$args], $cwd);
        $process->setTimeout(null);
        $process->run();

        return new ProcessResult(
            $process->getExitCode() ?? -1,
            $process->getOutput(),
            $process->getErrorOutput(),
        );
    }

    /**
     * Run an executable, streaming output live and forwarding SIGINT/SIGTERM to the child.
     *
     * @param list<string> $args
     */
    public function passthrough(string $executable, array $args = [], null|string $cwd = null): int
    {
        $process = new Process([$executable, ...$args], $cwd);
        $process->setTimeout(null);

        $stdout = fopen('php://stdout', 'wb');
        $stderr = fopen('php://stderr', 'wb');
        if ($stdout === false || $stderr === false) {
            $process->run();

            return $process->getExitCode() ?? 1;
        }

        $forwarding = false;

        try {
            $process->start(static function (string $type, string $buffer) use ($stdout, $stderr): void {
                fwrite($type === Process::ERR ? $stderr : $stdout, $buffer);
            });

            $forwarding = $this->forwardSignals($process);

            return $process->wait();
        } finally {
            if ($forwarding) {
                $this->stopForwarding($process);
            }

            fclose($stdout);
            fclose($stderr);
        }
    }

    /**
     * Forward termination signals from this process to the child so long-lived processes shut down
     * cleanly. Inside a Swoole coroutine (a phpdot/console command runs in one) Swoole disables
     * pcntl_signal() and raises a warning, so the signal is taken through Swoole's own listener
     * there; outside, through pcntl. No-op without either (e.g. Windows), where signals reach the
     * child via the OS. Swoole keeps one listener per signal and cannot give back the one it
     * replaces, so a process with listeners of its own (a server's) must not stream a child inside a
     * coroutine.
     *
     * @param Process $process
     *
     * @return bool Whether a Swoole listener now holds the signals, to be taken off once the child
     *              ends: a listener left on keeps the coroutine scheduler from ever ending.
     */
    private function forwardSignals(Process $process): bool
    {
        if ($this->inCoroutine()) {
            if (self::$forwarded === []) {
                $every = static function (int $signal): void {
                    foreach (self::$forwarded as $child) {
                        if ($child->isRunning()) {
                            $child->signal($signal);
                        }
                    }
                };
                SwooleProcess::signal(SIGINT, $every);
                SwooleProcess::signal(SIGTERM, $every);
            }

            self::$forwarded[spl_object_id($process)] = $process;

            return true;
        }

        $handler = static function (int $signal) use ($process): void {
            if ($process->isRunning()) {
                $process->signal($signal);
            }
        };

        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return false;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);

        return false;
    }

    /**
     * The child has ended: once no other is streamed, take the Swoole listeners off, so the coroutine
     * scheduler can end with the command.
     *
     * @param Process $process
     *
     * @return void
     */
    private function stopForwarding(Process $process): void
    {
        unset(self::$forwarded[spl_object_id($process)]);

        if (self::$forwarded === []) {
            SwooleProcess::signal(SIGINT, null);
            SwooleProcess::signal(SIGTERM, null);
        }
    }

    /**
     * @return bool Whether this runs inside a Swoole coroutine, where pcntl_signal() is disabled.
     */
    private function inCoroutine(): bool
    {
        return extension_loaded('swoole') && Coroutine::getCid() > 0;
    }
}
