<?php

declare(strict_types=1);

/**
 * A container holding what a test gives it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Tests\Support;

use Psr\Container\ContainerInterface;
use RuntimeException;

final readonly class ArrayContainer implements ContainerInterface
{
    /**
     * @param array<string, mixed> $services
     */
    public function __construct(
        private array $services,
    ) {}

    public function get(string $id): mixed
    {
        return $this->services[$id] ?? throw new RuntimeException("Nothing is bound for {$id}.");
    }

    public function has(string $id): bool
    {
        return isset($this->services[$id]);
    }
}
