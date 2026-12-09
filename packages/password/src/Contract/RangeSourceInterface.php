<?php

declare(strict_types=1);

/**
 * Gives the breached hashes that share a prefix, so a password is matched here and never sent.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Contract;

interface RangeSourceInterface
{
    /**
     * The rows for the first five characters of a SHA-1, one "SUFFIX:COUNT" per line; null when
     * the source could not answer.
     */
    public function range(string $prefix): string|null;
}
