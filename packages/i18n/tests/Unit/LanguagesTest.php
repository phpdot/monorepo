<?php

declare(strict_types=1);

/**
 * i18n reads its language list through the contract: its own list is config/i18n.php's, the default first, and the
 * translator speaks whatever list it is given, a missing key taken from that list's default.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\I18n\Tests\Unit;

use PHPdot\I18n\ConfigLanguages;
use PHPdot\I18n\I18nConfig;
use PHPdot\I18n\Tests\Fixtures\ArrayCache;
use PHPdot\I18n\Tests\Fixtures\ArrayLoader;
use PHPdot\I18n\Tests\Fixtures\ChangingLanguages;
use PHPdot\I18n\Translator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LanguagesTest extends TestCase
{
    #[Test]
    public function theConfigListKeepsTheConfigsOrder(): void
    {
        $languages = new ConfigLanguages(new I18nConfig(default: 'ar', supported: ['en', 'ar', 'fr']));

        self::assertSame(['en', 'ar', 'fr'], $languages->supported());
        self::assertSame('ar', $languages->default());
    }

    #[Test]
    public function aDefaultTheConfigLeavesOutIsStillSpokenAsItAlwaysWas(): void
    {
        $config = new I18nConfig(default: 'ar', supported: ['en']);
        $translator = new Translator(new ArrayLoader(['ar' => ['hello' => 'مرحبا'], 'en' => ['hello' => 'Hello']]), new ArrayCache(), $config);

        self::assertSame(['en', 'ar'], new ConfigLanguages($config)->supported());
        self::assertSame(['ar', 'مرحبا'], [$translator->getLanguage(), $translator->translate('hello')]);

        $translator->setLocale('en_GB');

        self::assertSame(['en', 'Hello'], [$translator->getLanguage(), $translator->translate('hello')]);
    }

    #[Test]
    public function theTranslatorSpeaksTheListItIsGivenNotTheConfigs(): void
    {
        $loader = new ArrayLoader(['en' => ['hello' => 'Hello', 'bye' => 'Goodbye'], 'fr' => ['hello' => 'Bonjour']]);
        $translator = new Translator($loader, new ArrayCache(), new I18nConfig(default: 'en', supported: ['en']), new ChangingLanguages(['en', 'fr']));

        $translator->setLocale('fr_CA');

        self::assertSame(['fr', 'CA', ['en', 'fr']], [$translator->getLanguage(), $translator->getRegion(), $translator->getSupported()]);
        self::assertSame(['Bonjour', 'Goodbye'], [$translator->translate('hello'), $translator->translate('bye')]);

        $translator->setLocale('de');

        self::assertSame('en', $translator->getLanguage());
    }

    #[Test]
    public function aListWhoseDefaultIsAnotherLanguageIsWhatAMissingKeyFallsBackTo(): void
    {
        $loader = new ArrayLoader(['en' => ['bye' => 'Goodbye'], 'ar' => ['bye' => 'مع السلامة', 'hello' => 'مرحبا']]);
        $translator = new Translator($loader, new ArrayCache(), new I18nConfig(), new ChangingLanguages(['ar', 'en']));

        self::assertSame(['ar', 'مرحبا'], [$translator->getLanguage(), $translator->translate('hello')]);

        $translator->setLocale('en');

        self::assertSame(['Goodbye', 'مرحبا'], [$translator->translate('bye'), $translator->translate('hello')]);
    }
}
