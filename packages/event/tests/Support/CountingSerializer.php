<?php

declare(strict_types=1);

/**
 * A serializer that stores an event's public properties as JSON and counts how often it was asked.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Tests\Support;

use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\EventSerializerInterface;
use RuntimeException;

final class CountingSerializer implements EventSerializerInterface
{
    public int $serialized = 0;

    /**
     * @var list<string>
     */
    public array $validated = [];

    /**
     * @param list<string> $unstorable Classes validate() refuses
     */
    public function __construct(
        private readonly array $unstorable = [],
    ) {}

    public function serialize(AsyncEventInterface $event): string
    {
        $this->serialized++;

        return (string) json_encode(get_object_vars($event));
    }

    public function deserialize(string $class, string $payload): AsyncEventInterface
    {
        throw new RuntimeException('Not used by these tests.');
    }

    public function validate(string $class): void
    {
        $this->validated[] = $class;

        if (in_array($class, $this->unstorable, true)) {
            throw new RuntimeException("its parameter 'user' is an object");
        }
    }
}
