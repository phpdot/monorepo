<?php

declare(strict_types=1);

/**
 * A key or a key set cannot be used. Its message never carries key material.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\Exception;

final class InvalidKeyException extends JwtException
{
    public static function unsupportedAlgorithm(string $algorithm): self
    {
        return new self("'{$algorithm}' is not an algorithm this package signs or verifies with.");
    }

    public static function unreadable(string $algorithm): self
    {
        return new self("The key is not a usable {$algorithm} key.");
    }

    public static function emptyKeyId(): self
    {
        return new self('A key needs an id.');
    }

    public static function insecureAddress(): self
    {
        return new self('A key set is fetched over https only.');
    }

    public static function noAlgorithms(): self
    {
        return new self('A verifier needs at least one allowed algorithm.');
    }
}
