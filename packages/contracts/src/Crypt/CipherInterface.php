<?php

declare(strict_types=1);

/**
 * Encrypts a value for one purpose and decrypts it again, so a package can keep a secret at rest
 * without owning the keys.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Crypt;

use SensitiveParameter;

interface CipherInterface
{
    /**
     * The value, sealed for this purpose. What is sealed for one purpose does not open for another.
     *
     * @param string $plain
     * @param string $purpose
     *
     * @return string
     */
    public function encrypt(#[SensitiveParameter] string $plain, string $purpose): string;

    /**
     * The value that was sealed for this purpose.
     *
     * @param string $sealed
     * @param string $purpose
     *
     * @return string
     */
    public function decrypt(string $sealed, string $purpose): string;
}
