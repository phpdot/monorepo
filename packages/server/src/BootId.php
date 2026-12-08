<?php

declare(strict_types=1);

/**
 * The identity of one boot of the server. Mint it once in the master, before the
 * workers fork, so every worker of the same boot shares it and the next boot has another.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server;

use Stringable;

final readonly class BootId implements Stringable
{
    /**
     * @param string $value The identity
     */
    public function __construct(
        public string $value,
    ) {}

    /**
     * A new identity: eight random hexadecimal characters.
     *
     * @return self
     */
    public static function mint(): self
    {
        return new self(bin2hex(random_bytes(4)));
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
