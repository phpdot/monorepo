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

use PHPdot\Container\Attribute\Singleton;
use Stringable;

#[Singleton]
final readonly class BootId implements Stringable
{
    /**
     * @var string The identity
     */
    public string $value;

    /**
     * @param null|string $value The identity; a new one is minted when none is given
     */
    public function __construct(null|string $value = null)
    {
        $this->value = $value ?? bin2hex(random_bytes(4));
    }

    /**
     * A new identity: eight random hexadecimal characters.
     *
     * @return self
     */
    public static function mint(): self
    {
        return new self();
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
