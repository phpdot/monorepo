<?php

declare(strict_types=1);

/**
 * One call gives a table its translated fields: a unique, restricting key per field, NOT NULL unless optional, and the
 * trigger that takes them with the row; a name that is not plain is refused before anything is written.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Tests\Integration\PostgreSql;

use PHPdot\Translatable\Exception\TranslatableException;
use PHPdot\Translatable\Schema\TranslatedColumns;
use PHPUnit\Framework\Attributes\Test;

final class TranslatedColumnsTest extends TranslatableTestCase
{
    #[Test]
    public function eachFieldIsAKeyToTranslatablesRequiredUnlessOptional(): void
    {
        $columns = $this->db->select(
            "SELECT column_name AS c, is_nullable AS n FROM information_schema.columns WHERE table_schema = ? AND table_name = 'things' AND column_name LIKE '%_trans_id' ORDER BY column_name",
            [$this->schema],
        )->toArray();
        $keys = $this->db->select(
            "SELECT conname AS k, confdeltype AS d FROM pg_constraint WHERE conrelid = ?::regclass AND contype = 'f' ORDER BY conname",
            ["{$this->schema}.things"],
        )->toArray();

        self::assertSame([['c' => 'description_trans_id', 'n' => 'YES'], ['c' => 'name_trans_id', 'n' => 'NO']], $columns);
        self::assertCount(2, $keys);
        self::assertSame(['r', 'r'], array_column($keys, 'd'));
        self::assertSame(['t' => 'things_forget_translations'], $this->db->selectOne('SELECT tgname AS t FROM pg_trigger WHERE tgrelid = ?::regclass AND NOT tgisinternal', ["{$this->schema}.things"]));
    }

    #[Test]
    public function aNameThatIsNotPlainIsRefusedBeforeAnythingIsWritten(): void
    {
        $calls = [
            ['things; DROP', ['title'], 'translatables', []],
            ["{$this->schema}.things", ['Title'], 'translatables', []],
            ["{$this->schema}.things", ['title_trans_id'], 'translatables', []],
            ["{$this->schema}.things", ['title'], 'translatables x', []],
            ["{$this->schema}.things", ['title'], 'translatables', ['subtitle']],
            ["{$this->schema}." . str_repeat('t', 40), [str_repeat('f', 15)], 'translatables', []],
        ];

        foreach ($calls as [$table, $fields, $translatables, $optional]) {
            try {
                TranslatedColumns::add($this->db->schema(), $table, $fields, $translatables, $optional);
                self::fail('Refused nothing: ' . json_encode([$table, $fields, $translatables, $optional]));
            } catch (TranslatableException) {
            }
        }

        self::assertSame(['n' => 0], $this->db->selectOne("SELECT count(*) AS n FROM information_schema.columns WHERE table_schema = ? AND column_name LIKE 'title%'", [$this->schema]));
    }
}
