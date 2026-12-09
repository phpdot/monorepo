<?php

declare(strict_types=1);

/**
 * A lookup for tests: it knows the passwords it was given, remembers what it was asked, and
 * can be made unable to answer.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Breach;

use PHPdot\Password\Contract\BreachLookupInterface;
use SensitiveParameter;

final class FakeBreachLookup implements BreachLookupInterface
{
    /**
     * @var list<string>
     */
    public array $asked = [];

    /**
     * @param list<string> $breached The passwords known from a breach
     * @param bool $away Whether the lookup cannot answer
     */
    public function __construct(
        private readonly array $breached = [],
        private readonly bool $away = false,
    ) {}

    public function breached(#[SensitiveParameter] string $password): bool|null
    {
        $this->asked[] = $password;

        return $this->away ? null : in_array($password, $this->breached, true);
    }
}
