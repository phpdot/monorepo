<?php

declare(strict_types=1);

/**
 * The request's Content-Security-Policy nonce: made on first ask, the same for the header and for every tag.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Security;

use PHPdot\Container\Attribute\Scoped;

#[Scoped(inherit: true)]
final class CspNonce
{
    private string|null $value = null;

    public function value(): string
    {
        return $this->value ??= rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }
}
