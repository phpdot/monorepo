<?php

declare(strict_types=1);

/**
 * A signer for tests: HMAC-SHA256 over the purpose and the data, with one key.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache\Tests\Support;

use PHPdot\Contracts\Crypt\SignerInterface;

final readonly class HmacSigner implements SignerInterface
{
    public function __construct(
        private string $key,
    ) {}

    public function mac(string $data, string $purpose): string
    {
        return hash_hmac('sha256', $purpose . ':' . $data, $this->key, true);
    }

    public function verifies(string $mac, string $data, string $purpose): bool
    {
        return hash_equals($this->mac($data, $purpose), $mac);
    }
}
