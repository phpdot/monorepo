<?php

declare(strict_types=1);

/**
 * The language list the languages table owns: the enabled languages, the default first. It is the same for everybody
 * and asked for by every request, so the worker holds it where it can be told of a change
 * ({@see WorkerMemoryInterface}), and whoever hears that the table changed has it let go of under {@see self::HELD}.
 * Anywhere else it is read once per request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable;

use Closure;
use PHPdot\Contracts\I18n\LanguagesInterface;
use PHPdot\Contracts\Server\WorkerMemoryInterface;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Exception\TranslatableException;

final class DatabaseLanguages implements LanguagesInterface
{
    /**
     * The name the list is held under.
     */
    public const string HELD = 'translatable.languages';

    /**
     * @var non-empty-list<string>|null
     */
    private array|null $supported = null;

    /**
     * @param DatabaseConnection|Closure(): DatabaseConnection $db The connection, or what gives it: a pooled one is
     *                                                             borrowed as it is given, and where the list is held
     *                                                             nothing is asked of it, so nobody waits for one
     */
    public function __construct(
        private readonly DatabaseConnection|Closure $db,
        private readonly TranslatableConfig $config,
        private readonly WorkerMemoryInterface|null $memory = null,
    ) {}

    /**
     * @throws TranslatableException When no enabled language is the default
     */
    public function supported(): array
    {
        return $this->supported ??= $this->memory === null ? $this->read() : $this->memory->get(self::HELD, $this->read(...));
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
        $db = $this->db instanceof Closure ? ($this->db)() : $this->db;
        $rows = $db->select("SELECT code, is_default FROM {$this->config->languagesTable} WHERE is_enabled ORDER BY is_default DESC, code")->toArray();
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
