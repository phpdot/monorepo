<?php

declare(strict_types=1);

/**
 * A value did not open: it was changed, sealed for another purpose, or sealed with a key that
 * is no longer configured. Which of them is never said.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto\Exception;

final class DecryptionFailedException extends CryptoException
{
    public static function forPurpose(string $purpose): self
    {
        return new self("The value does not open for '{$purpose}'.");
    }
}
