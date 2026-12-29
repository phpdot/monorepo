<?php

declare(strict_types=1);

/**
 * Stream Handler
 *
 * Appends formatted log records to a file it keeps open.
 * Creates the target directory if it does not exist.
 * Silently fails on write errors to prevent logging from crashing the application.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\TraceLog\Log\Handler;

use Closure;
use PHPdot\TraceLog\Log\Formatter\FormatterInterface;
use Swoole\Coroutine;
use Swoole\Runtime;
use Throwable;

final class StreamHandler implements HandlerInterface
{
    /**
     * @var resource|null
     */
    private mixed $file = null;

    /**
     * Which file that is, whatever it is called by now.
     */
    private int|null $inode = null;

    /**
     * Create a stream handler.
     *
     * @param string $path Absolute path to the log file
     * @param FormatterInterface $formatter The formatter to use for log records
     * @param int $minLevel Minimum log level this handler processes
     */
    public function __construct(
        private readonly string $path,
        private readonly FormatterInterface $formatter,
        private readonly int $minLevel = 100,
    ) {}

    /**
     * Handle a log record by formatting and writing it to the file.
     *
     * The file stays open from one record to the next. Each record is one write to a file opened to append, which no
     * other process's write can come into the middle of, so nobody waits for a lock.
     *
     * Silently fails if the directory cannot be created or the file cannot be
     * written — logging must never crash the application, so a formatter throw
     * or write failure drops the record.
     *
     * @param array<string, mixed> $record The log record to handle
     *
     * @return void
     */
    public function handle(array $record): void
    {
        $rawLevel = $record['level'] ?? 0;
        $level = is_int($rawLevel) ? $rawLevel : 0;

        if (!$this->isHandling($level)) {
            return;
        }

        try {
            $formatted = $this->formatter->format($record);
            self::unhooked(function () use ($formatted): void {
                $file = $this->open();

                if ($file !== null) {
                    @fwrite($file, $formatted);
                }
            });
        } catch (Throwable) {
        }
    }

    /**
     * The file that stands at the path now: one that was turned over or deleted meanwhile is left, and begun anew.
     *
     * @return resource|null
     */
    private function open(): mixed
    {
        clearstatcache(true, $this->path);
        $stands = is_file($this->path) ? fileinode($this->path) : false;

        if ($this->file !== null && $stands !== false && $stands === $this->inode) {
            return $this->file;
        }

        $directory = dirname($this->path);

        if (!is_dir($directory)) {
            @mkdir($directory, 0o755, true);
        }

        $file = @fopen($this->path, 'ab');
        $this->file = $file === false ? null : $file;
        $this->inode = $this->file === null ? null : (fstat($this->file)['ino'] ?? null);

        return $this->file;
    }

    /**
     * Swoole hands what a coroutine does with a file to a thread of its own and lets others run meanwhile. A line in
     * the log is written sooner than it is handed over, so for that long files are what they are outside a coroutine.
     *
     * @param Closure(): void $write
     */
    private static function unhooked(Closure $write): void
    {
        if (!class_exists(Runtime::class, false) || Coroutine::getCid() < 0) {
            $write();

            return;
        }

        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags($flags & ~(SWOOLE_HOOK_FILE | SWOOLE_HOOK_STDIO));

        try {
            $write();
        } finally {
            Runtime::setHookFlags($flags);
        }
    }

    /**
     * Determine whether this handler processes the given log level.
     *
     * @param int $level The log level to check
     *
     * @return bool True if the level meets or exceeds the minimum
     */
    public function isHandling(int $level): bool
    {
        return $level >= $this->minLevel;
    }
}
