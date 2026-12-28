<?php

declare(strict_types=1);

/**
 * Reads back a channel's file: the lines of one moment, or the newest.
 *
 * A file grows to tens of megabytes and whoever asks may be a request: the moment is found by halving the file, and
 * never more than a bounded part of it is read. Only the JSON format can be read back.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\TraceLog\Reader;

use DateTimeImmutable;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\TraceLog\TraceLogConfig;

#[Singleton]
final readonly class LogReader
{
    /**
     * The most one call reads from the moment it found.
     */
    private const int MOST_BYTES = 4_194_304;

    /**
     * A search ends when what is left to halve is no more than this, and is read.
     */
    private const int NEAR = 65_536;

    /**
     * Seconds two lines may stand in the other order: each is stamped before it is written, by many processes.
     */
    private const float OUT_OF_ORDER = 1.0;

    public function __construct(private TraceLogConfig $config) {}

    /**
     * The lines written between two moments, the oldest first.
     *
     * @param int $most The most that are given
     *
     * @return list<array<string, mixed>>
     */
    public function between(string $channel, float $from, float $to, int $most = 500): array
    {
        $file = $this->open($channel);

        if ($file === null) {
            return [];
        }

        try {
            $this->goTo($file, $from - self::OUT_OF_ORDER);
            $read = 0;
            $found = [];

            while (count($found) < $most && $read < self::MOST_BYTES && ($line = fgets($file)) !== false) {
                $read += strlen($line);
                $record = self::record($line);
                $at = $record === null ? null : self::at($record);

                if ($record === null || $at === null || $at < $from) {
                    continue;
                }

                if ($at > $to + self::OUT_OF_ORDER) {
                    break;
                }

                if ($at <= $to) {
                    $found[] = $record;
                }
            }

            return $found;
        } finally {
            fclose($file);
        }
    }

    /**
     * The newest lines, the newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function newest(string $channel, int $most = 50): array
    {
        $file = $this->open($channel);

        if ($file === null) {
            return [];
        }

        try {
            $size = self::size($file);
            $from = max(0, $size - self::MOST_BYTES);
            fseek($file, $from);

            if ($from > 0) {
                fgets($file);
            }

            $found = [];

            while (($line = fgets($file)) !== false) {
                $found[] = $line;

                if (count($found) > $most) {
                    array_shift($found);
                }
            }

            return array_values(array_filter(array_map(self::record(...), array_reverse($found)), static fn(array|null $record): bool => $record !== null));
        } finally {
            fclose($file);
        }
    }

    /**
     * When a line was stamped, in seconds; null for one without a time.
     *
     * @param array<string, mixed> $record
     */
    public static function at(array $record): float|null
    {
        $stamp = $record['timestamp'] ?? null;
        $read = is_string($stamp) ? DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $stamp) : false;

        return $read === false ? null : (float) $read->format('U.u');
    }

    /**
     * Stand at the start of a line from which on everything of the moment follows.
     *
     * @param resource $file
     */
    private function goTo($file, float $moment): void
    {
        $before = 0;
        $after = self::size($file);

        while ($after - $before > self::NEAR) {
            $middle = intdiv($before + $after, 2);
            fseek($file, $middle);
            fgets($file);
            $at = null;

            while ($at === null && ftell($file) < $after && ($line = fgets($file)) !== false) {
                $record = self::record($line);
                $at = $record === null ? null : self::at($record);
            }

            if ($at === null || $at >= $moment) {
                $after = $middle;
            } else {
                $before = $middle;
            }
        }

        fseek($file, $before);

        if ($before > 0) {
            fgets($file);
        }
    }

    /**
     * @return resource|null
     */
    private function open(string $channel)
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $channel) !== 1) {
            return null;
        }

        $file = @fopen(rtrim($this->config->basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $channel . '.log', 'r');

        return $file === false ? null : $file;
    }

    /**
     * @param resource $file
     */
    private static function size($file): int
    {
        fseek($file, 0, SEEK_END);

        return (int) ftell($file);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function record(string $line): array|null
    {
        $record = json_decode($line, true);

        if (!is_array($record)) {
            return null;
        }

        /**
         * @var array<string, mixed> $record
         */
        return $record;
    }
}
