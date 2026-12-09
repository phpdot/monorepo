<?php

declare(strict_types=1);

/**
 * The container a test hands the server: what it binds, and nothing else.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Tests\Support;

use PHPdot\Contracts\Logs\TracerInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;

final class Services implements ContainerInterface
{
    /**
     * @param array<string, mixed> $bound
     */
    public function __construct(private readonly array $bound = []) {}

    public static function traced(TracerInterface $tracer = new RecordingTracer()): self
    {
        return new self([TracerInterface::class => $tracer]);
    }

    public static function untraced(): self
    {
        return new self();
    }

    public function get(string $id): mixed
    {
        return $this->bound[$id] ?? throw new RuntimeException($id . ' is not bound');
    }

    public function has(string $id): bool
    {
        return isset($this->bound[$id]);
    }
}
