<?php

declare(strict_types=1);

namespace PHPdot\ErrorHandler\Tests\Unit\Fixture;

use PHPdot\Contracts\Logs\WriterInterface;

final class CapturingWriter implements WriterInterface
{
    /** @var list<array<string, mixed>> */
    public array $records = [];

    public function write(array $record): void
    {
        $this->records[] = $record;
    }
}
