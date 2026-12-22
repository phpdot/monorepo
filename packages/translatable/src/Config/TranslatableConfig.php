<?php

declare(strict_types=1);

/**
 * Where the translations live: the names of the three tables and the view, each optionally with its schema, and the
 * connection they are read and written on. The project's migration (translatable:migration) creates them under these
 * names; the package never touches the database itself.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Config;

use PHPdot\Container\Attribute\Config;
use PHPdot\Translatable\Exception\TranslatableException;

#[Config('translatable')]
final readonly class TranslatableConfig
{
    /**
     * @param string $languagesTable The languages the project speaks, optionally with its schema
     * @param string $translatablesTable One row per translated field of a row, optionally with its schema
     * @param string $translationsTable One text per translated field and language, optionally with its schema
     * @param string $view Every translated field's text in the request's language, optionally with its schema
     * @param string|null $connection The database connection they are read and written on; null for the default
     *
     * @throws TranslatableException When a name is not a plain table name
     */
    public function __construct(
        public string $languagesTable = 'languages',
        public string $translatablesTable = 'translatables',
        public string $translationsTable = 'translations',
        public string $view = 'translated',
        public string|null $connection = null,
    ) {
        foreach (['languagesTable' => $languagesTable, 'translatablesTable' => $translatablesTable, 'translationsTable' => $translationsTable, 'view' => $view] as $field => $name) {
            if (!self::plain($name)) {
                throw new TranslatableException("config/translatable.php: '{$field}' must be a plain table name, optionally with a schema; '{$name}' is not.");
            }
        }
    }

    /**
     * Whether a name is a table name the package may write into SQL as it is: lower case, optionally with a schema.
     */
    public static function plain(string $name): bool
    {
        return preg_match('/^[a-z_][a-z0-9_]{0,62}(\.[a-z_][a-z0-9_]{0,62})?$/D', $name) === 1;
    }
}
