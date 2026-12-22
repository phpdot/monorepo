<?php

declare(strict_types=1);

/**
 * The language list the languages table owns: the enabled languages, the default first. Read once per request and
 * kept for that request only, so a language turned on is spoken by the next request; the read costs well under a
 * millisecond, which no cache would be worth.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable;

use PHPdot\Contracts\I18n\LanguagesInterface;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Exception\TranslatableException;

final class DatabaseLanguages implements LanguagesInterface
{
    /**
     * @var non-empty-list<string>|null
     */
    private array|null $supported = null;

    public function __construct(
        private readonly DatabaseConnection $db,
        private readonly TranslatableConfig $config,
    ) {}

    /**
     * @throws TranslatableException When no enabled language is the default
     */
    public function supported(): array
    {
        return $this->supported ??= $this->read();
    }

    /**
     * @throws TranslatableException When no enabled language is the default
     */
    public function default(): string
    {
        return $this->supported()[0];
    }

    /**
     * @throws TranslatableException When no enabled language is the default
     *
     * @return non-empty-list<string>
     */
    private function read(): array
    {
        $rows = $this->db->select("SELECT code, is_default FROM {$this->config->languagesTable} WHERE is_enabled ORDER BY is_default DESC, code")->toArray();
        $codes = [];

        foreach ($rows as $row) {
            if (is_string($row['code'] ?? null)) {
                $codes[] = $row['code'];
            }
        }

        if ($codes === [] || ($rows[0]['is_default'] ?? false) !== true) {
            throw new TranslatableException("{$this->config->languagesTable} has no enabled default language: a missing translation would have nothing to fall back to.");
        }

        return $codes;
    }
}
