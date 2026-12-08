<?php

declare(strict_types=1);

/**
 * A transport that keeps what was published in an array and delivers it when consumed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Support;

use PHPdot\Contracts\Event\PublicationTransportInterface;
use RuntimeException;

final class ArrayTransport implements PublicationTransportInterface
{
    /**
     * @var list<array{string, int}>
     */
    public array $published = [];

    public int $refuseAfter = PHP_INT_MAX;

    public function publish(string $publicationId, int $priority = 0): void
    {
        if (count($this->published) >= $this->refuseAfter) {
            throw new RuntimeException('broker unreachable');
        }

        $this->published[] = [$publicationId, $priority];
    }

    public function consume(callable $handler): void
    {
        while ($this->published !== []) {
            [$id] = array_shift($this->published);
            $handler($id);
        }
    }
}
