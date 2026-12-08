<?php

declare(strict_types=1);

/**
 * A locale-aware translator stand-in for tests that records every language it is told.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Support;

use PHPdot\Contracts\I18n\LocaleAwareInterface;

final class Speaker implements LocaleAwareInterface
{
    /**
     * @var list<string>
     */
    public array $told = [];

    /**
     * @param list<string> $supported
     */
    public function __construct(
        private readonly array $supported,
    ) {}

    public function setLocale(string $locale): void
    {
        $this->told[] = $locale;
    }

    public function getSupported(): array
    {
        return $this->supported;
    }

    public function getLanguage(): string
    {
        return $this->told === [] ? 'en' : $this->told[array_key_last($this->told)];
    }
}
