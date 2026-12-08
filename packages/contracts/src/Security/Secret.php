<?php

declare(strict_types=1);

/**
 * A secret that cannot leak by accident: wherever it is turned into text it reads [redacted].
 * The raw value is given only to the code that asks for it by name.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Security;

use JsonSerializable;
use SensitiveParameter;
use Stringable;

final readonly class Secret implements Stringable, JsonSerializable
{
    public const string REDACTED = '[redacted]';

    public function __construct(
        #[SensitiveParameter]
        private string $value,
    ) {}

    /**
     * The raw value, for the one place that sends, hashes or stores it.
     */
    public function reveal(): string
    {
        return $this->value;
    }

    /**
     * Whether the other value is this secret, compared in constant time.
     */
    public function equals(#[SensitiveParameter] self|string $other): bool
    {
        return hash_equals($this->value, $other instanceof self ? $other->value : $other);
    }

    public function __toString(): string
    {
        return self::REDACTED;
    }

    public function jsonSerialize(): string
    {
        return self::REDACTED;
    }

    /**
     * @return array{value: string}
     */
    public function __debugInfo(): array
    {
        return ['value' => self::REDACTED];
    }
}
