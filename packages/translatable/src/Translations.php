<?php

declare(strict_types=1);

/**
 * Writes and reads translated fields. A row's translated field holds a translatables id in `<field>_trans_id`; its
 * texts, one per language, live in translations, and queries read them through the view in the request's language.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Query\Builder;
use PHPdot\Database\Query\Expression;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Exception\TranslatableException;

final readonly class Translations
{
    public function __construct(
        private DatabaseConnection $db,
        private TranslatableConfig $config,
    ) {}

    /**
     * Make a field's translations, one per language given, and return the id its row stores. It runs in the caller's
     * transaction, the one that makes the row: a translation never exists without its row.
     *
     * @param string $table The row's table, for an admin to see where it belongs
     * @param string $column The field ('app_name'), for an admin to see what is missing where
     * @param array<string, string> $texts Language code => text; the default language's text is required
     *
     * @throws TranslatableException When no transaction is open, a text is empty or the default language's is missing
     */
    public function create(string $table, string $column, array $texts): string
    {
        if ($this->db->transactionLevel() === 0) {
            throw new TranslatableException('A field\'s translations are made in the transaction that makes its row: open one first.');
        }

        $this->checked($texts);
        $default = $this->defaultLanguage();

        if (!isset($texts[$default])) {
            throw new TranslatableException("A translated field starts with the default language's text ('{$default}'): it is what every other language falls back to.");
        }

        $id = $this->db->insertGetKey("INSERT INTO {$this->config->translatablesTable} (table_name, column_name) VALUES (?, ?) RETURNING id", [$table, $column]);

        if ($id === '') {
            throw new TranslatableException("{$this->config->translatablesTable} gave back no id.");
        }

        $this->write($id, $texts);

        return $id;
    }

    /**
     * Set a field's text in each language given, adding the languages it did not have yet (a deleted one comes back
     * as a new text).
     *
     * @param array<string, string> $texts Language code => text
     *
     * @throws TranslatableException When a text is empty
     */
    public function update(string $transId, array $texts): void
    {
        $this->checked($texts);
        $this->write($transId, $texts);
    }

    /**
     * Delete one language's text of a field; the field then shows the default language's text there. The text keeps
     * its row (deleted_at), so the field's version moves; the default language's text is never deleted.
     *
     * @throws TranslatableException When the language is the default one
     *
     * @return bool Whether there was a text to delete
     */
    public function delete(string $transId, string $language): bool
    {
        if ($language === $this->defaultLanguage()) {
            throw new TranslatableException("The default language's text ('{$language}') is what every language falls back to: change it, never delete it.");
        }

        return $this->db->update("UPDATE {$this->config->translationsTable} SET deleted_at = clock_timestamp() WHERE trans_id = ? AND language = ? AND deleted_at IS NULL", [$transId, $language]) > 0;
    }

    /**
     * A field's text in every enabled language, the default first, null where it has none: an edit form's fields.
     *
     * @return array<string, string|null> Language code => text
     */
    public function editForm(string $transId): array
    {
        $form = [];
        $rows = $this->db->select(
            "SELECT l.code, t.text FROM {$this->config->languagesTable} l"
            . " LEFT JOIN {$this->config->translationsTable} t ON t.language = l.code AND t.trans_id = ? AND t.deleted_at IS NULL"
            . ' WHERE l.is_enabled ORDER BY l.is_default DESC, l.code',
            [$transId],
        )->toArray();

        foreach ($rows as $row) {
            if (is_string($row['code'] ?? null)) {
                $form[$row['code']] = is_string($row['text'] ?? null) ? $row['text'] : null;
            }
        }

        return $form;
    }

    /**
     * Join the view for each named field of the table under $alias and select its text under the field's own name
     * (`app_name`) and whether it fell back (`app_name_is_fallback`), never the `_trans_id` column.
     *
     * @param non-empty-list<string> $fields The fields, without `_trans_id`
     *
     * @throws TranslatableException When the alias or a field is not a plain lower-case name
     */
    public function join(Builder $query, string $alias, array $fields): Builder
    {
        foreach ($this->joined($alias, $fields) as $field => $joined) {
            $query->leftJoin("{$this->config->view} as {$joined}", "{$joined}.trans_id", '=', "{$alias}.{$field}_trans_id")
                ->addSelect([new Expression("{$joined}.text AS {$field}"), new Expression("{$joined}.is_fallback AS {$field}_is_fallback")]);
        }

        return $query;
    }

    /**
     * The row's version: the newest of its own modified_at and its joined fields' (join() first). A changed
     * translation moves it, though nothing touches the row.
     *
     * @param non-empty-list<string> $fields The fields join() joined
     * @param string|null $as The name it is selected under ('modified_at'); null for the bare expression
     *
     * @throws TranslatableException When the alias, a field or the name is not a plain lower-case name
     */
    public function version(string $alias, array $fields, string|null $as = null): Expression
    {
        if ($as !== null && preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $as) !== 1) {
            throw new TranslatableException("'{$as}' is not a plain lower-case name.");
        }

        $versions = ["{$alias}.modified_at"];

        foreach ($this->joined($alias, $fields) as $joined) {
            $versions[] = "{$joined}.modified_at";
        }

        return new Expression('GREATEST(' . implode(', ', $versions) . ')' . ($as === null ? '' : ' AS ' . $as));
    }

    /**
     * @param list<string> $fields
     *
     * @throws TranslatableException When the alias or a field is not a plain lower-case name
     *
     * @return array<string, string> Field => the alias its view join takes
     */
    private function joined(string $alias, array $fields): array
    {
        $joined = [];

        foreach ([$alias, ...$fields] as $name) {
            if (preg_match('/^[a-z_][a-z0-9_]{0,40}$/D', $name) !== 1) {
                throw new TranslatableException("'{$name}' is not a plain lower-case name.");
            }
        }

        foreach ($fields as $field) {
            $joined[$field] = "{$alias}_{$field}";

            if (strlen($joined[$field]) > 63 || strlen("{$field}_is_fallback") > 63) {
                throw new TranslatableException("'{$alias}' with '{$field}' makes a name longer than PostgreSQL's 63 characters, which it would cut and might clash.");
            }
        }

        return $joined;
    }

    /**
     * @param array<string, string> $texts
     *
     * @throws TranslatableException When none is given or a text is empty
     */
    private function checked(array $texts): void
    {
        if ($texts === []) {
            throw new TranslatableException('Give at least one language\'s text.');
        }

        foreach ($texts as $language => $text) {
            if ($text === '') {
                throw new TranslatableException("The text for '{$language}' is empty: delete the language's text instead.");
            }
        }
    }

    /**
     * @param array<string, string> $texts
     */
    private function write(string $transId, array $texts): void
    {
        $rows = [];
        $bindings = [];

        foreach ($texts as $language => $text) {
            $rows[] = '(?, ?, ?)';
            array_push($bindings, $transId, $language, $text);
        }

        $this->db->insert(
            "INSERT INTO {$this->config->translationsTable} AS t (trans_id, language, text) VALUES " . implode(', ', $rows)
            . ' ON CONFLICT (trans_id, language) WHERE deleted_at IS NULL DO UPDATE SET text = EXCLUDED.text WHERE t.text IS DISTINCT FROM EXCLUDED.text',
            $bindings,
        );
    }

    /**
     * @throws TranslatableException When no language is the default
     */
    private function defaultLanguage(): string
    {
        $code = $this->db->selectOne("SELECT code FROM {$this->config->languagesTable} WHERE is_default")['code'] ?? null;

        return is_string($code) ? $code : throw new TranslatableException("{$this->config->languagesTable} has no default language.");
    }
}
