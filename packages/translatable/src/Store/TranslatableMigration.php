<?php

declare(strict_types=1);

/**
 * The migration that creates the translation tables, as the text of a file the project keeps. The package never runs
 * it: `translatable:migration` writes it into the project, which runs it with its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Store;

use Locale;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Exception\TranslatableException;

final class TranslatableMigration
{
    /**
     * The migration's name after its date; a migration of this name in the project is this one.
     */
    public const string NAME = 'stored_content_is_translated';

    private const string SOURCE = <<<'PHP'
        <?php

        declare(strict_types=1);

        /**
         * The languages the project speaks and the translations of what it stores, written by translatable:migration.
         * The file is the project's: add the grants and row level security; TranslatableConfig names these tables.
         */

        use PHPdot\Database\Migration\Migration;
        use PHPdot\Database\Query\Expression;
        use PHPdot\Database\Schema\Blueprint;
        use PHPdot\Database\Schema\SchemaBuilder;

        return new class extends Migration {
            public function up(SchemaBuilder $schema): void
            {
                $schema->createFunction('{languages}_touch', <<<'PLPGSQL'
                    BEGIN
                        NEW.created_at := OLD.created_at;
                        NEW.modified_at := clock_timestamp();
                        RETURN NEW;
                    END;
                    PLPGSQL);

                /**
                 * The languages the project speaks: a code is a language ('ar'), never a locale. Exactly one, always
                 * enabled, is the default: the one a missing translation is taken from.
                 */
                $schema->create('{languages}', static function (Blueprint $table): void {
                    $table->uuid('id')->default(new Expression('uuidv7()'))->primary();
                    $table->string('code', 3)->unique()->comment('a language by its code: what a translation and app.language name');
                    $table->string('name', 64);
                    $table->string('native_name', 64);
                    $table->char('country', 2)->nullable();
                    $table->boolean('is_default')->default(false);
                    $table->boolean('is_enabled')->default(false);
                    $table->timestampTz('created_at')->default(new Expression('clock_timestamp()'));
                    $table->timestampTz('modified_at')->default(new Expression('clock_timestamp()'));

                    $table->unique(['is_default'], '{languages:bare}_default_unique')->where('is_default')->comment('the default language: what every missing translation falls back to');
                    $table->check('{languages:bare}_code_shape', "code ~ '^[a-z]{2,3}$'");
                    $table->check('{languages:bare}_country_shape', "country ~ '^[A-Z]{2}$'");
                    $table->check('{languages:bare}_default_enabled', 'is_enabled OR NOT is_default');
                    $table->trigger('{languages:bare}_touch')->before('update')->execute('{languages}_touch');
                });

                /**
                 * Only one default can exist (the unique index); at the end of each transaction there must be one.
                 */
                $schema->createFunction('{languages}_one_default', <<<'PLPGSQL'
                    BEGIN
                        IF (SELECT count(*) FROM {languages} WHERE is_default) <> 1 THEN
                            RAISE EXCEPTION 'Exactly one language is the default.'
                                USING ERRCODE = 'check_violation', CONSTRAINT = '{languages:bare}_one_default';
                        END IF;

                        RETURN NULL;
                    END;
                    PLPGSQL);

                $schema->getConnection()->statement(<<<'SQL'
                    CREATE CONSTRAINT TRIGGER {languages:bare}_one_default
                        AFTER INSERT OR UPDATE OF is_default OR DELETE ON {languages}
                        DEFERRABLE INITIALLY DEFERRED
                        FOR EACH ROW EXECUTE FUNCTION {languages}_one_default()
                    SQL);

                /**
                 * One translated field of one row, whose `<field>_trans_id` holds its id. table_name and column_name
                 * only tell an admin where it belongs, never link anything.
                 */
                $schema->create('{translatables}', static function (Blueprint $table): void {
                    $table->uuid('id')->default(new Expression('uuidv7()'))->primary();
                    $table->string('table_name', 127);
                    $table->string('column_name', 63);
                    $table->timestampTz('created_at')->default(new Expression('clock_timestamp()'));
                    $table->timestampTz('modified_at')->default(new Expression('clock_timestamp()'));

                    $table->index(['table_name', 'column_name'], '{translatables:bare}_where_idx')->comment('an admin listing what is translated, or missing, in one table and column');
                    $table->trigger('{translatables:bare}_touch')->before('update')->execute('{languages}_touch');
                });

                $schema->createFunction('{translations}_touch', <<<'PLPGSQL'
                    BEGIN
                        NEW.created_at := OLD.created_at;
                        NEW.modified_at := clock_timestamp();
                        NEW.updated_at := CASE WHEN NEW.text IS DISTINCT FROM OLD.text THEN NEW.modified_at ELSE OLD.updated_at END;
                        RETURN NEW;
                    END;
                    PLPGSQL);

                /**
                 * One field's text in one language: updated_at is when its text last changed, modified_at when the row
                 * last did. A deleted text keeps its row (deleted_at), so the field's version still moves.
                 */
                $schema->create('{translations}', static function (Blueprint $table): void {
                    $table->uuid('id')->default(new Expression('uuidv7()'))->primary();
                    $table->uuid('trans_id');
                    $table->string('language', 3);
                    $table->text('text');
                    $table->timestampTz('created_at')->default(new Expression('clock_timestamp()'));
                    $table->timestampTz('updated_at')->default(new Expression('clock_timestamp()'));
                    $table->timestampTz('modified_at')->default(new Expression('clock_timestamp()'));
                    $table->timestampTz('deleted_at')->nullable();

                    /**
                     * A field's texts go with the field (cascade); a language with texts is turned off, never deleted
                     * (restrict), so no text is lost by accident.
                     */
                    $table->foreign('trans_id')->references('id')->on('{translatables}')->cascadeOnDelete();
                    $table->foreign('language')->references('code')->on('{languages}')->restrictOnDelete();
                    $table->unique(['trans_id', 'language'], '{translations:bare}_once_per_language')->where('deleted_at IS NULL')->comment('a field\'s live text in one language: what the view and the edit form read');
                    $table->index(['trans_id', 'modified_at'], '{translations:bare}_version_idx')->comment('every text of a field, deleted ones too: its version, read from the index alone');
                    $table->index(['language'], '{translations:bare}_language_idx')->comment('every text of one language: what is missing in it, and the language\'s restrict check');
                    $table->check('{translations:bare}_text_given', "text <> ''");
                    $table->trigger('{translations:bare}_touch')->before('update')->execute('{translations}_touch');
                });

                /**
                 * A deleted row takes the translatables its `<field>_trans_id` columns hold, and their translations go
                 * by the cascade; TranslatedColumns::add() puts it on a table.
                 */
                $schema->createFunction('{translatables}_forget', <<<'PLPGSQL'
                    DECLARE
                        gone uuid[];
                    BEGIN
                        SELECT array_agg(value::uuid) INTO gone
                            FROM jsonb_each_text(to_jsonb(OLD))
                            WHERE key LIKE '%\_trans\_id' AND value IS NOT NULL;

                        IF gone IS NOT NULL THEN
                            DELETE FROM {translatables} WHERE id = ANY (gone);
                        END IF;

                        RETURN NULL;
                    END;
                    PLPGSQL, securityDefiner: true, searchPath: '{search_path}');

                /**
                 * Each field's text in app.language (unset or empty: the default language), else the default's, saying
                 * when it fell back, and the field's version; security_invoker: a reader needs its own rights.
                 */
                $schema->getConnection()->statement(<<<'SQL'
                    CREATE VIEW {view} WITH (security_invoker = true) AS
                    SELECT t.id AS trans_id,
                           COALESCE(asked.text, fallback.text) AS text,
                           COALESCE(asked.language, fallback.language) AS language,
                           asked.id IS NULL AS is_fallback,
                           GREATEST(t.modified_at, versions.modified_at) AS modified_at
                      FROM {translatables} t
                      LEFT JOIN {languages} d ON d.is_default
                      LEFT JOIN {languages} l
                             ON l.code = COALESCE(NULLIF(current_setting('app.language', true), ''), d.code) AND l.is_enabled
                      LEFT JOIN {translations} asked
                             ON asked.trans_id = t.id AND asked.language = l.code AND asked.deleted_at IS NULL
                      LEFT JOIN {translations} fallback
                             ON fallback.trans_id = t.id AND fallback.language = d.code AND fallback.deleted_at IS NULL
                      LEFT JOIN LATERAL (SELECT max(v.modified_at) AS modified_at FROM {translations} v WHERE v.trans_id = t.id) versions ON true
                    SQL);

                $schema->getConnection()->table('{languages}')->insert([
                    'code' => '{language}',
                    'name' => '{language_name}',
                    'native_name' => '{native_name}',
                    'is_default' => true,
                    'is_enabled' => true,
                ]);
            }

            public function down(SchemaBuilder $schema): void
            {
                $schema->getConnection()->statement('DROP VIEW IF EXISTS {view}');
                $schema->dropIfExists('{translations}');
                $schema->dropIfExists('{translatables}');
                $schema->dropIfExists('{languages}');
                $schema->dropFunctionIfExists('{translatables}_forget');
                $schema->dropFunctionIfExists('{translations}_touch');
                $schema->dropFunctionIfExists('{languages}_one_default');
                $schema->dropFunctionIfExists('{languages}_touch');
            }
        };

        PHP;

    /**
     * The file's text, with the table names the configuration gives and the language it starts with, enabled and
     * the default.
     *
     * @param string $language The project's default language ('en'), never a locale
     *
     * @throws TranslatableException When the language is not a language code
     */
    public static function source(TranslatableConfig $config, string $language): string
    {
        if (preg_match('/^[a-z]{2,3}$/D', $language) !== 1) {
            throw new TranslatableException("The default language must be a language code ('en', 'ar'), never a locale; '{$language}' is not.");
        }

        $names = [];

        foreach (['languages' => $config->languagesTable, 'translatables' => $config->translatablesTable, 'translations' => $config->translationsTable, 'view' => $config->view] as $key => $name) {
            $names['{' . $key . '}'] = $name;
            $names['{' . $key . ':bare}'] = self::bare($name);
        }

        $dot = strrpos($config->translatablesTable, '.');
        $names['{search_path}'] = 'pg_catalog, ' . ($dot === false ? 'public' : substr($config->translatablesTable, 0, $dot)) . ', pg_temp';
        $names['{language}'] = $language;
        $names['{language_name}'] = self::quoted(Locale::getDisplayLanguage($language, 'en'), $language);
        $names['{native_name}'] = self::quoted(Locale::getDisplayLanguage($language, $language), $language);

        return strtr(self::SOURCE, $names);
    }

    /**
     * A table's name without its schema.
     */
    public static function bare(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? $name : substr($name, $dot + 1);
    }

    /**
     * A language's name as it sits inside a single-quoted PHP string.
     */
    private static function quoted(string|false $name, string $language): string
    {
        return addcslashes($name === false || $name === '' ? $language : $name, "'\\");
    }
}
