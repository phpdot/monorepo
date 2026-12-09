<?php

declare(strict_types=1);

/**
 * Keeps every record the trace engine writes.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support;

use PHPdot\Contracts\Logs\WriterInterface;

final class Written implements WriterInterface
{
    /** @var list<array<string, mixed>> */
    public array $records = [];

    public function write(array $record): void
    {
        $this->records[] = $record;
    }
}
