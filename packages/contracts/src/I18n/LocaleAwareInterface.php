<?php

declare(strict_types=1);

/**
 * Something that speaks one of several languages and can be told which to use.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\I18n;

interface LocaleAwareInterface
{
    public function setLocale(string $locale): void;

    /**
     * @return list<string> The language codes it can speak
     */
    public function getSupported(): array;

    /**
     * The language code in use.
     */
    public function getLanguage(): string;
}
