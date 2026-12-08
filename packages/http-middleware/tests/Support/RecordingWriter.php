<?php

declare(strict_types=1);

/**
 * A trace writer for tests that keeps every record it is given.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Support;

use PHPdot\Contracts\Logs\WriterInterface;

final class RecordingWriter implements WriterInterface
{
    /**
     * @var list<array<string, mixed>>
     */
    public array $records = [];

    public function write(array $record): void
    {
        $this->records[] = $record;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function logs(): array
    {
        return array_values(array_filter(
            $this->records,
            static fn(array $record): bool => ($record['type'] ?? null) === 'log',
        ));
    }
}
