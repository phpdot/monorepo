<?php

declare(strict_types=1);

/**
 * A writer for tests: captures every exported record and can fire a hook mid-write.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Psr3Bridge\Tests\Support;

use Closure;
use PHPdot\Contracts\Logs\WriterInterface;

final class CapturingWriter implements WriterInterface
{
    /** @var list<array<string, mixed>> */
    public array $records = [];

    /** @var (Closure(): void)|null */
    public null|Closure $onWrite = null;

    public function write(array $record): void
    {
        $this->records[] = $record;

        $this->onWrite?->__invoke();
    }
}
