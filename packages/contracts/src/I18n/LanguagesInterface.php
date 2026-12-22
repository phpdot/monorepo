<?php

declare(strict_types=1);

/**
 * The project's language list: which languages it speaks and which one it falls back to. Whoever owns the list
 * implements it (a config file, a table); the translator and anything else that needs the list read it here.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\I18n;

interface LanguagesInterface
{
    /**
     * @return non-empty-list<string> The languages the project speaks ('ar', 'en'), in the owner's order, the default
     *                                among them
     */
    public function supported(): array;

    /**
     * The language a missing translation is taken from; always one of supported().
     */
    public function default(): string;
}
