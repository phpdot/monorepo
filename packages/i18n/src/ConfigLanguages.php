<?php

declare(strict_types=1);

/**
 * The language list config/i18n.php gives: i18n's own, so it runs with no database. A project that keeps its
 * languages elsewhere (a table) binds LanguagesInterface to its own list instead. The list is the config's, in its
 * order; a default the config leaves out is spoken all the same, as it always was, and is added at the end.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\I18n;

use PHPdot\Contracts\I18n\LanguagesInterface;

final readonly class ConfigLanguages implements LanguagesInterface
{
    /**
     * @var non-empty-list<string>
     */
    private array $supported;

    public function __construct(
        private I18nConfig $config,
    ) {
        $this->supported = array_values(array_unique([...$config->supported, $config->default]));
    }

    public function supported(): array
    {
        return $this->supported;
    }

    public function default(): string
    {
        return $this->config->default;
    }
}
