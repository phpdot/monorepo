<?php

declare(strict_types=1);

/**
 * Where the public keys that verify tokens come from.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\Contract;

interface KeySourceInterface
{
    /**
     * The keys as JWKs, by key id.
     *
     * @param bool $fresh Ask the origin again instead of answering from what is kept — for a key id nobody has seen, after the issuer rotated its keys. A source may decline when it asked too recently
     *
     * @return array<string, array<string, mixed>>
     */
    public function keys(bool $fresh = false): array;
}
