<?php

declare(strict_types=1);

/**
 * Gives a table its translated fields in one call from its own migration: a `<field>_trans_id` column per field, each
 * a unique foreign key to translatables, and the trigger that deletes them with the row. The key restricts: a field's
 * translatable goes only after its row has, by that trigger, never under a row that still holds it.
 *
 * Give it a table with no rows yet (a required field is NOT NULL). A row never points a field at another
 * translatable: its texts change through Translations::update(), so no translatable is ever left behind.
 *
 * It lives here, not in phpdot/database: it only uses the schema builder's public API, and the database package must
 * never know what a translation is.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Schema;

use PHPdot\Database\Schema\Blueprint;
use PHPdot\Database\Schema\SchemaBuilder;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Exception\TranslatableException;
use PHPdot\Translatable\Store\TranslatableMigration;

final class TranslatedColumns
{
    /**
     * @param string $table The table, optionally with its schema ('control.apps')
     * @param non-empty-list<string> $fields The translated fields ('app_name'); each becomes `<field>_trans_id`
     * @param string $translatables The translatables table as config/translatable.php names it
     * @param list<string> $optional The fields a row may leave without a translation (the column takes NULL)
     *
     * @throws TranslatableException When a name is not a plain lower-case name, or an optional field is not a field
     */
    public static function add(SchemaBuilder $schema, string $table, array $fields, string $translatables = 'translatables', array $optional = []): void
    {
        foreach ([$table, $translatables] as $name) {
            if (!TranslatableConfig::plain($name)) {
                throw new TranslatableException("'{$name}' is not a plain table name, optionally with a schema.");
            }
        }

        foreach ($fields as $field) {
            if (preg_match('/^[a-z_][a-z0-9_]{0,40}$/D', $field) !== 1 || str_ends_with($field, '_trans_id')) {
                throw new TranslatableException("'{$field}' is not a field name: give it without '_trans_id', lower case.");
            }
        }

        if (array_diff($optional, $fields) !== []) {
            throw new TranslatableException('An optional field must be one of the fields: ' . implode(', ', array_diff($optional, $fields)) . '.');
        }

        $bare = TranslatableMigration::bare($table);

        foreach ($fields as $field) {
            if (strlen("{$bare}_{$field}_trans_id_unique") > 63 || strlen("{$bare}_forget_translations") > 63) {
                throw new TranslatableException("'{$bare}' with '{$field}' makes a name longer than PostgreSQL's 63 characters, which it would cut and might clash.");
            }
        }

        $schema->table($table, static function (Blueprint $blueprint) use ($bare, $fields, $translatables, $optional): void {
            foreach ($fields as $field) {
                $blueprint->uuid($field . '_trans_id')->nullable(in_array($field, $optional, true));
                $blueprint->unique([$field . '_trans_id'], "{$bare}_{$field}_trans_id_unique")->comment("one row's {$field}: a field's translations belong to one row");
                $blueprint->foreign($field . '_trans_id')->references('id')->on($translatables)->restrictOnDelete();
            }

            $blueprint->trigger($bare . '_forget_translations')->after('delete')->execute($translatables . '_forget');
        });
    }
}
