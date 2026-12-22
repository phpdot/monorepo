<?php

declare(strict_types=1);

/**
 * A translated field is made with its row, read in the connection's language through the view, falls back to the
 * default language saying so, is edited per language, and its version moves with any of its texts.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Tests\Integration\PostgreSql;

use PHPdot\Database\Exception\CheckViolationException;
use PHPdot\Database\Exception\ForeignKeyViolationException;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Exception\RefusalException;
use PHPdot\Database\Exception\UniqueViolationException;
use PHPdot\Translatable\Exception\TranslatableException;
use PHPUnit\Framework\Attributes\Test;

final class TranslationsTest extends TranslatableTestCase
{
    #[Test]
    public function aFieldIsMadeOnlyInsideTheTransactionThatMakesItsRow(): void
    {
        try {
            $this->translations->create('things', 'name', ['en' => 'Notes']);
            self::fail('A field was made outside a transaction.');
        } catch (TranslatableException $refused) {
            self::assertStringContainsString('open one first', $refused->getMessage());
        }

        self::assertSame(['n' => 0], $this->db->selectOne("SELECT count(*) AS n FROM {$this->schema}.translatables"));
    }

    #[Test]
    public function aFieldStartsWithTheDefaultLanguagesTextAndNoTextIsEmpty(): void
    {
        foreach ([['ar' => 'ملاحظات'], ['en' => ''], []] as $texts) {
            try {
                $this->thing('notes', $texts);
                self::fail('Refused nothing: ' . json_encode($texts));
            } catch (TranslatableException) {
            }
        }

        self::assertSame(['n' => 0], $this->db->selectOne("SELECT count(*) AS n FROM {$this->schema}.translatables"));
    }

    #[Test]
    public function aLanguageTheTableDoesNotHaveIsRefusedByTheDatabase(): void
    {
        $this->expectException(ForeignKeyViolationException::class);

        $this->thing('notes', ['en' => 'Notes', 'de' => 'Notizen']);
    }

    #[Test]
    public function aFieldIsReadInTheConnectionsLanguage(): void
    {
        $id = $this->thing('notes', ['en' => 'Notes', 'ar' => 'ملاحظات'], ['en' => 'Write things down', 'ar' => 'دوّن الأشياء']);
        $this->db->setting('app.language', 'ar');

        $read = $this->read($id);

        self::assertSame(['ملاحظات', false, 'دوّن الأشياء', false], [$read['name'], $read['name_is_fallback'], $read['description'], $read['description_is_fallback']]);
        self::assertArrayNotHasKey('name_trans_id', $read);
    }

    #[Test]
    public function aMissingTranslationIsTheDefaultLanguagesTextAndSaysItFellBack(): void
    {
        $id = $this->thing('notes', ['en' => 'Notes', 'ar' => 'ملاحظات'], ['en' => 'Write things down']);
        $this->db->setting('app.language', 'ar');

        $read = $this->read($id);

        self::assertSame(['ملاحظات', false, 'Write things down', true], [$read['name'], $read['name_is_fallback'], $read['description'], $read['description_is_fallback']]);
    }

    #[Test]
    public function withNoLanguageSetTheDefaultIsReadAsItselfNotAsAFallback(): void
    {
        $id = $this->thing('notes', ['en' => 'Notes', 'ar' => 'ملاحظات']);

        foreach ([null, ''] as $language) {
            if ($language !== null) {
                $this->db->setting('app.language', $language);
            }

            $read = $this->read($id);

            self::assertSame(['Notes', false], [$read['name'], $read['name_is_fallback']], var_export($language, true));
        }
    }

    #[Test]
    public function aLanguageNotEnabledFallsBackThoughItHasAText(): void
    {
        $id = $this->thing('notes', ['en' => 'Notes', 'fr' => 'Notes en français']);
        $this->db->setting('app.language', 'fr');

        $read = $this->read($id);

        self::assertSame(['Notes', true], [$read['name'], $read['name_is_fallback']]);
    }

    #[Test]
    public function anOptionalFieldLeftEmptyReadsAsNothing(): void
    {
        $id = $this->thing('notes', ['en' => 'Notes']);

        $read = $this->read($id);

        self::assertSame([null, null], [$read['description'], $read['description_is_fallback']]);
    }

    #[Test]
    public function theEditFormHoldsEveryEnabledLanguageTheDefaultFirst(): void
    {
        $name = $this->transId($this->thing('notes', ['en' => 'Notes', 'fr' => 'Notes en français']), 'name');

        self::assertSame(['en' => 'Notes', 'ar' => null], $this->translations->editForm($name));

        $this->db->update("UPDATE {$this->schema}.languages SET is_enabled = true WHERE code = 'fr'");

        self::assertSame(['en' => 'Notes', 'ar' => null, 'fr' => 'Notes en français'], $this->translations->editForm($name));
    }

    #[Test]
    public function anUpdateChangesALanguageAndAddsAnotherAndTheVersionMovesThoughTheRowIsUntouched(): void
    {
        $id = $this->thing('notes', ['en' => 'Notes']);
        $name = $this->transId($id, 'name');
        $before = $this->read($id);
        $row = $this->db->selectOne("SELECT modified_at FROM {$this->schema}.things WHERE id = ?", [$id]);

        $this->translations->update($name, ['en' => 'My notes', 'ar' => 'ملاحظاتي']);

        $after = $this->read($id);
        self::assertSame(['en' => 'My notes', 'ar' => 'ملاحظاتي'], $this->translations->editForm($name));
        self::assertGreaterThan($before['version'], $after['version']);
        self::assertSame($row, $this->db->selectOne("SELECT modified_at FROM {$this->schema}.things WHERE id = ?", [$id]));
    }

    #[Test]
    public function theSameTextAgainChangesNothingAndANewOneMarksWhenItChanged(): void
    {
        $name = $this->transId($this->thing('notes', ['en' => 'Notes']), 'name');
        $stamps = fn(): array|null => $this->db->selectOne("SELECT updated_at, modified_at FROM {$this->schema}.translations WHERE trans_id = ?", [$name]);
        $first = $stamps();

        $this->translations->update($name, ['en' => 'Notes']);
        self::assertSame($first, $stamps());

        $this->translations->update($name, ['en' => 'My notes']);
        $changed = $stamps();
        self::assertNotNull($changed);
        self::assertGreaterThan($first['updated_at'] ?? '', $changed['updated_at']);
        self::assertSame($changed['updated_at'], $changed['modified_at']);
    }

    #[Test]
    public function aDeletedTextFallsBackMovesTheVersionAndMayBeWrittenAgain(): void
    {
        $id = $this->thing('notes', ['en' => 'Notes', 'ar' => 'ملاحظات']);
        $name = $this->transId($id, 'name');
        $this->db->setting('app.language', 'ar');
        $before = $this->read($id);

        self::assertTrue($this->translations->delete($name, 'ar'));
        self::assertFalse($this->translations->delete($name, 'ar'));

        $after = $this->read($id);
        self::assertSame(['Notes', true], [$after['name'], $after['name_is_fallback']]);
        self::assertGreaterThan($before['version'], $after['version']);
        self::assertSame(['en' => 'Notes', 'ar' => null], $this->translations->editForm($name));

        $this->translations->update($name, ['ar' => 'ملاحظاتي']);

        self::assertSame('ملاحظاتي', $this->read($id)['name']);
        self::assertGreaterThan($after['version'], $this->read($id)['version']);
    }

    #[Test]
    public function theDefaultLanguagesTextIsNeverDeleted(): void
    {
        $name = $this->transId($this->thing('notes', ['en' => 'Notes']), 'name');

        $this->expectException(TranslatableException::class);

        $this->translations->delete($name, 'en');
    }

    #[Test]
    public function aDeletedRowTakesItsTranslatablesAndTheirTranslations(): void
    {
        $kept = $this->thing('drive', ['en' => 'Drive']);
        $id = $this->thing('notes', ['en' => 'Notes', 'ar' => 'ملاحظات'], ['en' => 'Write things down']);
        $this->translations->delete($this->transId($id, 'name'), 'ar');

        $this->db->delete("DELETE FROM {$this->schema}.things WHERE id = ?", [$id]);

        self::assertSame(['n' => 1], $this->db->selectOne("SELECT count(*) AS n FROM {$this->schema}.translatables"));
        self::assertSame(['n' => 1], $this->db->selectOne("SELECT count(*) AS n FROM {$this->schema}.translations"));
        self::assertSame('Drive', $this->read($kept)['name']);
    }

    #[Test]
    public function aTranslatableHeldByARowCannotBeDeletedUnderIt(): void
    {
        $name = $this->transId($this->thing('notes', ['en' => 'Notes']), 'name');

        try {
            $this->db->delete("DELETE FROM {$this->schema}.translatables WHERE id = ?", [$name]);
            self::fail('A translatable was deleted under its row.');
        } catch (QueryException $refused) {
            self::assertStringContainsString('SQLSTATE[23001]', $refused->getMessage());
            self::assertNotInstanceOf(RefusalException::class, $refused);
        }
    }

    #[Test]
    public function aFieldsTranslationsBelongToOneRow(): void
    {
        $name = $this->transId($this->thing('notes', ['en' => 'Notes']), 'name');

        $this->expectException(UniqueViolationException::class);

        $this->db->insert("INSERT INTO {$this->schema}.things (code, name_trans_id) VALUES ('copy', ?)", [$name]);
    }

    #[Test]
    public function exactlyOneEnabledLanguageIsTheDefault(): void
    {
        $refusals = [
            "UPDATE {$this->schema}.languages SET is_default = true WHERE code = 'ar'" => UniqueViolationException::class,
            "UPDATE {$this->schema}.languages SET is_enabled = false WHERE code = 'en'" => CheckViolationException::class,
        ];

        foreach ($refusals as $sql => $refusal) {
            try {
                $this->db->update($sql);
                self::fail("Refused nothing: {$sql}");
            } catch (UniqueViolationException|CheckViolationException $refused) {
                self::assertInstanceOf($refusal, $refused);
            }
        }

        try {
            $this->db->transaction(fn(): int => $this->db->update("UPDATE {$this->schema}.languages SET is_default = false WHERE code = 'en'"));
            self::fail('A transaction left no default language.');
        } catch (CheckViolationException $refused) {
            self::assertSame('COMMIT', $refused->getSql());
        }

        self::assertSame(['code' => 'en'], $this->db->selectOne("SELECT code FROM {$this->schema}.languages WHERE is_default"));

        $this->db->transaction(function (): void {
            $this->db->update("UPDATE {$this->schema}.languages SET is_default = false WHERE code = 'en'");
            $this->db->update("UPDATE {$this->schema}.languages SET is_default = true WHERE code = 'ar'");
        });

        self::assertSame(['code' => 'ar'], $this->db->selectOne("SELECT code FROM {$this->schema}.languages WHERE is_default"));
    }

    #[Test]
    public function aNameThatIsNotPlainNeverReachesTheQuery(): void
    {
        foreach ([['t; DROP', ['name']], ['t', ['name, x']], ['T', ['name']], [str_repeat('a', 30), [str_repeat('n', 33)]]] as [$alias, $fields]) {
            try {
                $this->translations->join($this->db->table("{$this->schema}.things as t"), $alias, $fields);
                self::fail("Took '{$alias}'.");
            } catch (TranslatableException) {
            }
        }

        $this->expectException(TranslatableException::class);

        $this->translations->version('t', ['name'], as: 'v; DROP');
    }
}
