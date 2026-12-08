<?php

declare(strict_types=1);

/**
 * Who a socket belongs to, as the server knows it. It is set once when the socket opens, kept
 * in the worker's memory, and never sent to anyone.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Realtime;

final readonly class SocketIdentity
{
    /**
     * @param string $id Whoever the application acts for on this socket; empty for a socket nobody identified
     * @param array<string, bool|float|int|string|null> $attributes Other ids the application needs beside it
     */
    public function __construct(
        public string $id,
        public array $attributes = [],
    ) {}

    public function attribute(string $name): bool|float|int|string|null
    {
        return $this->attributes[$name] ?? null;
    }
}
