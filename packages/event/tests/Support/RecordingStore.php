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
use PHPdot\Contracts\Event\PublicationStoreInterface;
use RuntimeException;
use Throwable;

final class RecordingStore implements PublicationStoreInterface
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

    public function claim(int $limit): array
    {
        return [];
    }

    public function start(string $id): Publication|null
    {
        return null;
    }

    public function complete(string $id): void {}

    public function fail(string $id, Throwable $reason, bool $permanent = false): void
    {
        throw new RuntimeException('Not used by these tests.');
    }

    public function failed(int $limit = 100): array
    {
        return [];
    }

    public function retry(string $id): bool
    {
        return false;
    }

    public function prune(int $olderThanSeconds): int
    {
        return 0;
    }

    public function stuck(int $limit = 100): array
    {
        return [];
    }

    public function counts(): array
    {
        return [];
    }
}
