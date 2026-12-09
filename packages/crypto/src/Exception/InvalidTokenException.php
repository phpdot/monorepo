<?php

declare(strict_types=1);

/**
 * A token was asked for too short to be safe.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto\Exception;

final class InvalidTokenException extends CryptoException
{
    public static function tooShort(int $least): self
    {
        return new self("A token is at least {$least} random bytes.");
    }
}
