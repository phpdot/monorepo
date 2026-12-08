<?php

declare(strict_types=1);

/**
 * Signs a value for one purpose and checks such a signature, so a package can sign without owning the keys.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Crypt;

interface SignerInterface
{
    /**
     * The signature of the data for this purpose, as raw bytes. Another purpose gives another signature.
     *
     * @param string $data
     * @param string $purpose
     *
     * @return string
     */
    public function mac(string $data, string $purpose): string;

    /**
     * Whether the raw signature is one of ours for this data and purpose, compared in constant time.
     * A signature made with a key that has since been rotated may still verify.
     *
     * @param string $mac
     * @param string $data
     * @param string $purpose
     *
     * @return bool
     */
    public function verifies(string $mac, string $data, string $purpose): bool;
}
