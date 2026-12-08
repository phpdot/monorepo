<?php

declare(strict_types=1);

/**
 * The current key, its id, and the older keys that still open and verify what they sealed and
 * signed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto\Config;

use PHPdot\Container\Attribute\Config;
use SensitiveParameter;

#[Config('crypto')]
final readonly class CryptoConfig
{
    /**
     * @param string $key The current key: at least 32 bytes, as crypto:key prints it
     * @param int $keyId The current key's id; raise it with every new key
     * @param array<int, string>|string $older Older keys by id, or the same as text: "1:key,2:key"
     */
    public function __construct(
        #[SensitiveParameter]
        public string $key = '',
        public int $keyId = 1,
        #[SensitiveParameter]
        public array|string $older = [],
    ) {}
}
