<?php

declare(strict_types=1);

/**
 * A language list a test changes between requests, standing in for one a table owns; also the container that holds it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\I18n\Tests\Fixtures;

use PHPdot\Contracts\I18n\LanguagesInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;

final class ChangingLanguages implements LanguagesInterface, ContainerInterface
{
    /**
     * @param non-empty-list<string> $supported The default first
     */
    public function __construct(
        public array $supported,
    ) {}

    public function supported(): array
    {
        return $this->supported;
    }

    public function default(): string
    {
        return $this->supported[0];
    }

    public function get(string $id): self
    {
        return $id === LanguagesInterface::class ? $this : throw new RuntimeException("Nothing here: {$id}");
    }

    public function has(string $id): bool
    {
        return $id === LanguagesInterface::class;
    }
}
