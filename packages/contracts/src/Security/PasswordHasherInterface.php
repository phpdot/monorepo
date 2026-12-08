<?php

declare(strict_types=1);

/**
 * Hashes a password for storage and verifies one against its hash, so the code that signs a
 * person in never owns the algorithm or its secrets.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Security;

use SensitiveParameter;

interface PasswordHasherInterface
{
    /**
     * The hash to store. Hashing the same password twice never gives the same text.
     */
    public function hash(#[SensitiveParameter] string $plain): string;

    /**
     * Whether the password is the one the hash was made from.
     */
    public function verify(#[SensitiveParameter] string $plain, string $hash): bool;

    /**
     * Whether the hash was made with settings that are no longer current, and should be made
     * again the next time its password is at hand.
     */
    public function needsRehash(string $hash): bool;
}
