<?php

declare(strict_types=1);

/**
 * Each test gets the tables the written migration makes, in a schema of its own, with English the default and Arabic
 * enabled, French not, and a table of things whose name and description are translated; the schema goes after.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Tests\Integration\PostgreSql;

use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Query\Expression;
use PHPdot\Database\Schema\Blueprint;
use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Schema\TranslatedColumns;
use PHPdot\Translatable\Tests\Support\WrittenMigration;
use PHPdot\Translatable\Translations;
use PHPUnit\Framework\TestCase;

abstract class TranslatableTestCase extends TestCase
{
    protected DatabaseConnection $db;

    protected TranslatableConfig $config;

    protected Translations $translations;

    protected string $schema;

    protected function setUp(): void
    {
        $this->db = new DatabaseConnection(new PostgresConfig(
            host: self::env('PG_HOST', '127.0.0.1'),
            port: (int) self::env('PG_PORT', '5432'),
            database: self::env('PG_DB', 'phpdot_test'),
            username: self::env('PG_USER', 'postgres'),
            password: self::env('PG_PASS', 'postgres'),
        ));
        $this->schema = 'translatable_' . bin2hex(random_bytes(4));
        $this->config = new TranslatableConfig(
            languagesTable: "{$this->schema}.languages",
            translatablesTable: "{$this->schema}.translatables",
            translationsTable: "{$this->schema}.translations",
            view: "{$this->schema}.translated",
        );
        $this->translations = new Translations($this->db, $this->config);

        $this->db->schema()->createSchema($this->schema);
        WrittenMigration::load($this->config)->up($this->db->schema());
        $this->db->insert("INSERT INTO {$this->schema}.languages (code, name, native_name, is_enabled) VALUES ('ar', 'Arabic', 'العربية', true), ('fr', 'French', 'français', false)");

        $this->db->schema()->create("{$this->schema}.things", static function (Blueprint $table): void {
            $table->uuid('id')->default(new Expression('uuidv7()'))->primary();
            $table->string('code', 20);
            $table->timestampTz('modified_at')->default(new Expression('clock_timestamp()'));
        });
        TranslatedColumns::add($this->db->schema(), "{$this->schema}.things", ['name', 'description'], $this->config->translatablesTable, optional: ['description']);
    }

    protected function tearDown(): void
    {
        while ($this->db->transactionLevel() > 0) {
            $this->db->rollBack();
        }

        $this->db->setting('app.language', '');
        $this->db->schema()->dropSchema($this->schema, cascade: true);
        $this->db->close();
    }

    /**
     * A thing made as a project makes one: its translations and its row in one transaction.
     *
     * @param array<string, string> $names
     * @param array<string, string>|null $descriptions
     */
    protected function thing(string $code, array $names, array|null $descriptions = null): string
    {
        return $this->db->transaction(function () use ($code, $names, $descriptions): string {
            $name = $this->translations->create("{$this->schema}.things", 'name', $names);
            $description = $descriptions === null ? null : $this->translations->create("{$this->schema}.things", 'description', $descriptions);

            return $this->db->insertGetKey("INSERT INTO {$this->schema}.things (code, name_trans_id, description_trans_id) VALUES (?, ?, ?) RETURNING id", [$code, $name, $description]);
        });
    }

    /**
     * The thing as a page reads it, in the connection's language.
     *
     * @return array<string, mixed>
     */
    protected function read(string $id): array
    {
        $query = $this->db->table("{$this->schema}.things as t")->select(['t.id', 't.code'])->where('t.id', '=', $id);
        $this->translations->join($query, 't', ['name', 'description']);
        $query->addSelect([$this->translations->version('t', ['name', 'description'], as: 'version')]);

        return $query->first() ?? [];
    }

    /**
     * The translatable id a thing's field holds.
     */
    protected function transId(string $id, string $field): string
    {
        $value = $this->db->selectOne("SELECT {$field}_trans_id AS v FROM {$this->schema}.things WHERE id = ?", [$id])['v'] ?? null;

        return is_string($value) ? $value : '';
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
