<?php

declare(strict_types=1);

/**
 * A PSR-11 container test double: runs one factory per id on every get() and counts the calls.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Support;

use Closure;
use LogicException;
use Psr\Container\ContainerInterface;

final class ArrayContainer implements ContainerInterface
{
    public int $resolutions = 0;

    /**
     * @param array<string, Closure(): mixed> $factories
     */
    public function __construct(
        private readonly array $factories,
    ) {}

    public function get(string $id): mixed
    {
        $factory = $this->factories[$id] ?? throw new LogicException("No factory for '{$id}'.");
        $this->resolutions++;

        return $factory();
    }

    public function has(string $id): bool
    {
        return isset($this->factories[$id]);
    }
}
