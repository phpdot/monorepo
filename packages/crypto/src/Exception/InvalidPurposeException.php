<?php

declare(strict_types=1);

/**
 * A value was sealed or signed for no purpose.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto\Exception;

final class InvalidPurposeException extends CryptoException
{
    public static function empty(): self
    {
        return new self('Every value is sealed or signed for a purpose; an empty one was given.');
    }
}
