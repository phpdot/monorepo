<?php

declare(strict_types=1);

namespace PHPdot\TraceLog\Tests\Reader;

use PHPdot\TraceLog\Reader\LogReader;
use PHPdot\TraceLog\TraceLogConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LogReaderTest extends TestCase
{
    private const int BEGAN = 1_800_000_000;

    private string $folder;

    private LogReader $reader;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/phpdot-log-reader-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
        $this->reader = new LogReader(new TraceLogConfig(basePath: $this->folder));
    }

    protected function tearDown(): void
    {
        @unlink($this->folder . '/http.log');
        rmdir($this->folder);
    }

    #[Test]
    public function theLinesOfOneMomentAreFoundAnywhereInALargeFile(): void
    {
        $this->write(range(0, 29_999));

        foreach ([0, 1, 777, 15_000, 29_990] as $second) {
            self::assertSame([$second, $second + 1, $second + 2], $this->numbers($this->reader->between('http', self::BEGAN + $second, self::BEGAN + $second + 2)));
        }

        self::assertSame([], $this->reader->between('http', self::BEGAN + 40_000, self::BEGAN + 40_010));
        self::assertSame([], $this->reader->between('http', self::BEGAN - 100, self::BEGAN - 50));
    }

    #[Test]
    public function linesThatStandInTheOtherOrderAreFoundAllTheSame(): void
    {
        $this->write([1, 2, 4, 3, 6, 5, 7]);

        self::assertSame([4, 3, 5], $this->numbers($this->reader->between('http', self::BEGAN + 3, self::BEGAN + 5)));
    }

    #[Test]
    public function noMoreAreGivenThanAskedFor(): void
    {
        $this->write(range(0, 99));

        self::assertCount(7, $this->reader->between('http', self::BEGAN, self::BEGAN + 99, 7));
    }

    #[Test]
    public function theNewestComeFirst(): void
    {
        $this->write(range(0, 29_999));

        self::assertSame([29_999, 29_998, 29_997], $this->numbers($this->reader->newest('http', 3)));
    }

    #[Test]
    public function aLineCutShortIsPassedOver(): void
    {
        $this->write([1, 2]);
        file_put_contents($this->folder . '/http.log', '{"timestamp":"2027-0', FILE_APPEND);

        self::assertSame([2, 1], $this->numbers($this->reader->newest('http', 5)));
        self::assertSame([1, 2], $this->numbers($this->reader->between('http', self::BEGAN, self::BEGAN + 10)));
    }

    #[Test]
    public function aChannelWithoutAFileAndANameThatIsNoneGiveNothing(): void
    {
        self::assertSame([], $this->reader->newest('nothing'));
        self::assertSame([], $this->reader->between('../http', 0.0, 9e9));
        self::assertSame([], $this->reader->newest("http\n"));
    }

    /**
     * @param list<int> $seconds
     */
    private function write(array $seconds): void
    {
        $lines = '';

        foreach ($seconds as $second) {
            $lines .= json_encode(['timestamp' => gmdate('Y-m-d\TH:i:s', self::BEGAN + $second) . '.000000+00:00', 'message' => 'request.handled', 'context' => ['number' => $second, 'padding' => str_repeat('x', 100)]]) . "\n";
        }

        file_put_contents($this->folder . '/http.log', $lines);
    }

    /**
     * @param list<array<string, mixed>> $records
     *
     * @return list<mixed>
     */
    private function numbers(array $records): array
    {
        return array_map(static fn(array $record): mixed => is_array($record['context'] ?? null) ? $record['context']['number'] ?? null : null, $records);
    }
}
