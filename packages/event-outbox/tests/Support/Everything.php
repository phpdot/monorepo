<?php

declare(strict_types=1);

/**
 * A fixture for the serializer and worker tests.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Support;

use DateTimeImmutable;
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;

final readonly class Everything implements AsyncEventInterface
{
    /**
     * @param array<mixed> $tags
     */
    public function __construct(
        public Envelope $envelope,
        public string $text,
        public int $count,
        public float $ratio,
        public bool $flag,
        public array $tags,
        public Provider $provider,
        public DateTimeImmutable $at,
        public string|null $note = null,
    ) {}
}
