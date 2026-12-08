<?php

declare(strict_types=1);

/**
 * A container holding what it was given.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Support;

use Psr\Container\ContainerInterface;
use RuntimeException;

final readonly class ArrayContainer implements ContainerInterface
{
    /**
     * @param array<string, object> $entries
     */
    public function __construct(
        private array $entries,
    ) {}

    public function get(string $id): object
    {
        return $this->entries[$id] ?? throw new RuntimeException("Nothing is bound to {$id}.");
    }

    public function has(string $id): bool
    {
        return isset($this->entries[$id]);
    }
}
