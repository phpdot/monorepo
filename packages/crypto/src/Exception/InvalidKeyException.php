<?php

declare(strict_types=1);

/**
 * The configured keys cannot be used. Its message never carries a key.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto\Exception;

final class InvalidKeyException extends CryptoException
{
    public static function missing(): self
    {
        return new self('Nothing can be sealed or signed without a key: set crypto.key.');
    }

    public static function tooShort(string $which, int $bytes): self
    {
        return new self("The {$which} key is too short: a key is at least {$bytes} bytes. Generate one with crypto:key.");
    }

    public static function invalidId(int $id): self
    {
        return new self("A key id is a number from 1 to 999999999; {$id} was given.");
    }

    public static function sameId(int $id): self
    {
        return new self("An older key carries the current key's id ({$id}); every key has its own id.");
    }

    public static function unreadableOlder(): self
    {
        return new self('Each older key is written as id:key, separated by commas.');
    }
}
