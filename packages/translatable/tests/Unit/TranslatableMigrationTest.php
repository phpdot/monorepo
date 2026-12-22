<?php

declare(strict_types=1);

/**
 * The written migration carries the configured names everywhere and starts with the language given, by its names in
 * English and in itself; a locale is never a language.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Translatable\Tests\Unit;

use PHPdot\Translatable\Config\TranslatableConfig;
use PHPdot\Translatable\Exception\TranslatableException;
use PHPdot\Translatable\Store\TranslatableMigration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TranslatableMigrationTest extends TestCase
{
    #[Test]
    public function theConfiguredNamesReplaceEveryPlaceholder(): void
    {
        $source = TranslatableMigration::source(new TranslatableConfig('control.languages', 'control.translatables', 'control.translations', 'control.translated'), 'ar');

        self::assertDoesNotMatchRegularExpression('/\{(languages|translatables|translations|view|search_path|language|language_name|native_name)(:bare)?\}/', $source);
        self::assertStringContainsString("create('control.translations'", $source);
        self::assertStringContainsString('CREATE VIEW control.translated', $source);
        self::assertStringContainsString("'translations_once_per_language'", $source);
        self::assertStringContainsString("searchPath: 'pg_catalog, control, pg_temp'", $source);
        self::assertStringContainsString("'code' => 'ar',\n            'name' => 'Arabic',\n            'native_name' => 'العربية',", $source);
    }

    #[Test]
    public function tablesWithoutASchemaLiveInPublic(): void
    {
        self::assertStringContainsString("searchPath: 'pg_catalog, public, pg_temp'", TranslatableMigration::source(new TranslatableConfig(), 'en'));
    }

    #[Test]
    public function aLocaleIsNeverTheStartingLanguage(): void
    {
        foreach (['en_US', 'EN', 'e', "en'"] as $language) {
            try {
                TranslatableMigration::source(new TranslatableConfig(), $language);
                self::fail("Took '{$language}'.");
            } catch (TranslatableException) {
            }
        }

        $this->expectException(TranslatableException::class);

        new TranslatableConfig(view: 'Translated');
    }
}
