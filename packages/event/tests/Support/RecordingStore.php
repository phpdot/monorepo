<?php

declare(strict_types=1);

/**
 * A publication store that only remembers what it was asked to record.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Tests\Support;

use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationRecorderInterface;
use Throwable;

final class RecordingStore implements PublicationRecorderInterface
{
    /**
     * @var list<list<Publication>>
     */
    public array $batches = [];

    public function __construct(
        private readonly Throwable|null $refusal = null,
    ) {}

    /**
     * @return list<Publication>
     */
    public function recorded(): array
    {
        return array_merge(...$this->batches);
    }

    public function record(array $publications): void
    {
        if ($this->refusal !== null) {
            throw $this->refusal;
        }

        $this->batches[] = $publications;
    }
}
