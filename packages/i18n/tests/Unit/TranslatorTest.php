<?php

declare(strict_types=1);

namespace PHPdot\I18n\Tests\Unit;

use ArrayObject;
use Closure;
use DateTimeImmutable;
use IntlDateFormatter;
use NumberFormatter;
use PHPdot\Contracts\I18n\LocaleAwareInterface;
use PHPdot\Contracts\I18n\MessageTranslatorInterface;
use PHPdot\I18n\I18nConfig;
use PHPdot\I18n\Loader\LoaderInterface;
use PHPdot\I18n\Loader\PhpArrayLoader;
use PHPdot\I18n\Tests\Fixtures\ArrayCache;
use PHPdot\I18n\Tests\Fixtures\ArrayLoader;
use PHPdot\I18n\Translator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TranslatorTest extends TestCase
{
    private PhpArrayLoader $loader;

    private ArrayCache $cache;

    private I18nConfig $config;

    protected function setUp(): void
    {
        $this->config = new I18nConfig(
            default: 'en',
            supported: ['en', 'ar'],
            paths: [__DIR__ . '/../Fixtures/lang'],
        );
        $this->loader = new PhpArrayLoader($this->config);
        $this->cache = new ArrayCache();
    }

    private function createTranslator(
        null|LoaderInterface $loader = null,
        null|ArrayCache $cache = null,
        null|I18nConfig $config = null,
    ): Translator {
        return new Translator(
            $loader ?? $this->loader,
            $cache ?? $this->cache,
            $config ?? $this->config,
        );
    }

    // --- contract ---

    #[Test]
    public function isLocaleAwareSoAMiddlewareCanSetItsLanguageWithoutKnowingIt(): void
    {
        $translator = $this->createTranslator();

        self::assertInstanceOf(LocaleAwareInterface::class, $translator);

        $translator->setLocale($translator->getSupported()[0]);

        self::assertSame($translator->getSupported()[0], $translator->getLanguage());
    }

    #[Test]
    public function implementsMessageTranslatorInterface(): void
    {
        self::assertInstanceOf(MessageTranslatorInterface::class, $this->createTranslator());
    }

    // --- setLocale ---

    #[Test]
    public function setsLocaleLanguageRegionFromFullLocale(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar_JO');

        self::assertSame('ar_JO', $translator->getLocale());
        self::assertSame('ar', $translator->getLanguage());
        self::assertSame('JO', $translator->getRegion());
    }

    #[Test]
    public function setsLocaleWithoutRegion(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar');

        self::assertSame('ar', $translator->getLocale());
        self::assertSame('ar', $translator->getLanguage());
        self::assertSame('', $translator->getRegion());
    }

    #[Test]
    public function fallsBackToDefaultForUnsupportedLanguage(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('fr_FR');

        self::assertSame('en', $translator->getLocale());
        self::assertSame('en', $translator->getLanguage());
        self::assertSame('', $translator->getRegion());
    }

    #[Test]
    public function setLocaleTwiceUpdatesCorrectly(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar_JO');
        $translator->setLocale('ar_SA');

        self::assertSame('ar_SA', $translator->getLocale());
        self::assertSame('SA', $translator->getRegion());
    }

    #[Test]
    public function setLocaleFromSupportedBackToDefault(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar_JO');
        $translator->setLocale('en');

        self::assertSame('en', $translator->getLocale());
        self::assertSame('en', $translator->getLanguage());
        self::assertSame('', $translator->getRegion());
    }

    #[Test]
    public function defaultStateIsDefaultLanguage(): void
    {
        $translator = $this->createTranslator();

        self::assertSame('en', $translator->getLocale());
        self::assertSame('en', $translator->getLanguage());
        self::assertSame('', $translator->getRegion());
    }

    // --- translate ---

    #[Test]
    public function translatesSimpleKeyWithParams(): void
    {
        $translator = $this->createTranslator();
        $result = $translator->translate('messages.welcome', ['name' => 'Omar']);

        self::assertSame('Welcome, Omar!', $result);
    }

    #[Test]
    public function translatesKeyWithoutParams(): void
    {
        $translator = $this->createTranslator();

        self::assertSame('Goodbye!', $translator->translate('messages.goodbye'));
    }

    #[Test]
    public function returnsBracketedPlaceholderForMissingKey(): void
    {
        $translator = $this->createTranslator();

        self::assertSame('[missing.key]', $translator->translate('missing.key'));
    }

    #[Test]
    public function fallsBackToDefaultLanguageForMissingKeyInCurrentLanguage(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar');

        self::assertSame('Page not found', $translator->translate('errors.not_found'));
    }

    #[Test]
    public function fallsBackToDefaultWhenCurrentIsDefaultAndKeyMissing(): void
    {
        $translator = $this->createTranslator();

        self::assertSame('[totally.missing]', $translator->translate('totally.missing'));
    }

    #[Test]
    public function translatesInArabicWhenKeyExistsInArabic(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar');

        self::assertSame('مع السلامة!', $translator->translate('messages.goodbye'));
    }

    #[Test]
    public function translatesWithArabicLocaleAndParams(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar_JO');

        $result = $translator->translate('messages.welcome', ['name' => 'Omar']);
        self::assertSame('مرحباً Omar!', $result);
    }

    #[Test]
    public function icuPluralFormattingWithOne(): void
    {
        $translator = $this->createTranslator();

        self::assertSame('1 item', $translator->translate('messages.items', ['count' => 1]));
    }

    #[Test]
    public function icuPluralFormattingWithMany(): void
    {
        $translator = $this->createTranslator();

        self::assertSame('5 items', $translator->translate('messages.items', ['count' => 5]));
    }

    #[Test]
    public function icuPluralFormattingWithZero(): void
    {
        $translator = $this->createTranslator();

        self::assertSame('0 items', $translator->translate('messages.items', ['count' => 0]));
    }

    #[Test]
    public function icuSelectWithAutoInjectedRegionJO(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('en_JO');

        self::assertSame('Hello from Jordan!', $translator->translate('messages.greeting'));
    }

    #[Test]
    public function icuSelectWithAutoInjectedRegionSA(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('en_SA');

        self::assertSame('Hello from Saudi Arabia!', $translator->translate('messages.greeting'));
    }

    #[Test]
    public function icuSelectWithAutoInjectedRegionOther(): void
    {
        $translator = $this->createTranslator();

        self::assertSame('Hello from the world!', $translator->translate('messages.greeting'));
    }

    #[Test]
    public function autoInjectsLocaleRegionLang(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar_JO');

        // greeting template uses _region_ — if auto-injected, should match JO
        $result = $translator->translate('messages.greeting');
        self::assertSame('Hello from Jordan!', $result);
    }

    #[Test]
    public function userParamsDoNotOverrideAutoInjected(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('en_JO');

        // User passes _region_ = 'SA' but auto-injection should override since it merges after
        // Actually checking the code: params = array_merge($params, auto) — auto wins
        $result = $translator->translate('messages.greeting', ['_region_' => 'SA']);
        self::assertSame('Hello from Jordan!', $result);
    }

    #[Test]
    public function templateWithNoPlaceholdersAndParamsStillWorks(): void
    {
        $translator = $this->createTranslator();

        $result = $translator->translate('messages.goodbye', ['extra' => 'ignored']);
        self::assertSame('Goodbye!', $result);
    }

    /**
     * A text is no date: ICU cannot format it.
     */
    #[Test]
    public function returnsRawTemplateWhenFormatterFails(): void
    {
        self::assertSame('{at, date, long}', $this->say('en', '{at, date, long}', ['at' => 'yesterday']));
    }

    #[Test]
    public function aDateMayNameItsPartsByASkeleton(): void
    {
        self::assertSame('December 13, 2026', $this->say('en', '{at, date, ::dMMMMyyyy}', ['at' => new DateTimeImmutable('2026-12-13 12:00:00')]));
    }

    // --- missing keys ---

    #[Test]
    public function tracksMissingKeys(): void
    {
        $translator = $this->createTranslator();
        $translator->translate('nonexistent.key');

        $missing = $translator->getMissing();

        self::assertArrayHasKey('en', $missing);
        self::assertContains('nonexistent.key', $missing['en']);
    }

    #[Test]
    public function doesNotTrackDuplicateMissingKeys(): void
    {
        $translator = $this->createTranslator();
        $translator->translate('nonexistent.key');
        $translator->translate('nonexistent.key');

        self::assertCount(1, $translator->getMissing()['en']);
    }

    #[Test]
    public function tracksMultipleDifferentMissingKeys(): void
    {
        $translator = $this->createTranslator();
        $translator->translate('missing.one');
        $translator->translate('missing.two');

        $missing = $translator->getMissing()['en'];
        self::assertCount(2, $missing);
        self::assertContains('missing.one', $missing);
        self::assertContains('missing.two', $missing);
    }

    #[Test]
    public function tracksMissingKeysPerLanguage(): void
    {
        $translator = $this->createTranslator();
        $translator->translate('only.in.default.missing');

        $translator->setLocale('ar');
        $translator->translate('ar.only.missing');

        $missing = $translator->getMissing();
        self::assertArrayHasKey('en', $missing);
        self::assertArrayHasKey('ar', $missing);
    }

    #[Test]
    public function getMissingReturnsEmptyBeforeAnyTranslation(): void
    {
        $translator = $this->createTranslator();

        self::assertSame([], $translator->getMissing());
    }

    // --- exposed ---

    // --- exposed: prefix matching (no wildcards) ---

    #[Test]
    public function exposedFillsFromTheDefaultLanguageOfNow(): void
    {
        $words = new ArrayLoader(['en' => ['js.a' => 'English'], 'ar' => ['js.a' => 'Arabic'], 'fr' => ['js.b' => 'French']]);
        $asked = fn(string $default): array => (function () use ($words, $default): array {
            $translator = $this->createTranslator($words, null, new I18nConfig(default: $default, supported: ['en', 'ar', 'fr']));
            $translator->setLocale('fr');

            return $translator->exposed(['js']);
        })();

        self::assertSame('English', $asked('en')['js.a'] ?? null);
        self::assertSame('Arabic', $asked('ar')['js.a'] ?? null, 'over the same cache');
    }

    #[Test]
    public function exposedPrefixMatchesChildrenAndExact(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['js.buttons']);

        self::assertArrayHasKey('js.buttons.save', $exposed);
        self::assertArrayHasKey('js.buttons.cancel', $exposed);
        self::assertArrayNotHasKey('js.errors.required', $exposed);
    }

    #[Test]
    public function exposedMultiplePrefixes(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['js.buttons', 'js.errors']);

        self::assertArrayHasKey('js.buttons.save', $exposed);
        self::assertArrayHasKey('js.errors.required', $exposed);
    }

    #[Test]
    public function exposedExactKeyMatch(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['js.buttons.save']);

        self::assertArrayHasKey('js.buttons.save', $exposed);
        self::assertCount(1, $exposed);
    }

    #[Test]
    public function exposedDoesNotMatchPartialSegment(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['message']);

        self::assertArrayNotHasKey('messages.welcome', $exposed);
    }

    #[Test]
    public function exposedReturnsEmptyForEmptyPatterns(): void
    {
        $translator = $this->createTranslator();

        self::assertSame([], $translator->exposed([]));
    }

    // --- exposed: language merging ---

    #[Test]
    public function exposedMergesCurrentAndDefaultLanguage(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar');

        $exposed = $translator->exposed(['messages']);

        self::assertArrayHasKey('messages.welcome', $exposed);
        self::assertArrayHasKey('messages.items', $exposed);
    }

    #[Test]
    public function exposedCurrentLanguageWinsOverDefault(): void
    {
        $translator = $this->createTranslator();
        $translator->setLocale('ar');

        $exposed = $translator->exposed(['messages']);

        self::assertSame('مرحباً {name}!', $exposed['messages.welcome']);
    }

    #[Test]
    public function exposedDefaultLanguageDoesNotDuplicate(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['messages']);

        self::assertArrayHasKey('messages.welcome', $exposed);
    }

    #[Test]
    public function whatPatternsPickIsWorkedOutOnceForEveryRequest(): void
    {
        $loader = new class implements LoaderInterface {
            /**
             * @var array<string, string>
             */
            public array $words = ['js.save' => 'Save', 'app.name' => 'net'];

            public function loadAll(string $language): array
            {
                return $this->words;
            }
        };
        self::assertSame(['js.save' => 'Save'], $this->createTranslator($loader)->exposed(['js']));
        self::assertSame(['app.name' => 'net'], $this->createTranslator($loader)->exposed(['app']), 'each set of patterns has its own');

        $loader->words = ['js.save' => 'Keep'];
        $this->cache->delete('i18n.en');
        self::assertSame(['js.save' => 'Save'], $this->createTranslator($loader)->exposed(['js']), 'the catalogue is not gone through again');

        $this->createTranslator($loader)->clearCache('en');
        self::assertSame(['js.save' => 'Keep'], $this->createTranslator($loader)->exposed(['js']));
    }

    #[Test]
    public function aMessageWithNothingToFillInIsWhatItSaysAndAQuotedOneIsStillRead(): void
    {
        $loader = new class implements LoaderInterface {
            public function loadAll(string $language): array
            {
                return ['plain' => "Two  spaces, 50% & a # \n", 'quoted' => "It''s '{'here'}'"];
            }
        };
        $translator = $this->createTranslator($loader);

        self::assertSame("Two  spaces, 50% & a # \n", $translator->translate('plain', ['unused' => 1]));
        self::assertSame("It's {here}", $translator->translate('quoted'));
    }

    // --- exposed: single-segment wildcard (*) ---

    #[Test]
    public function exposedSingleWildcardMatchesOneSegment(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['js.*.save']);

        // js.buttons.save matches — * = buttons
        self::assertArrayHasKey('js.buttons.save', $exposed);
        // js.buttons.cancel does NOT match — last segment is cancel, not save
        self::assertArrayNotHasKey('js.buttons.cancel', $exposed);
    }

    #[Test]
    public function exposedWildcardAtEnd(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['js.buttons.*']);

        self::assertArrayHasKey('js.buttons.save', $exposed);
        self::assertArrayHasKey('js.buttons.cancel', $exposed);
        // Does NOT match js.errors.required — first segment after js is errors, not buttons
        self::assertArrayNotHasKey('js.errors.required', $exposed);
    }

    #[Test]
    public function exposedWildcardAtStart(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['*.welcome']);

        // messages.welcome matches — * = messages
        self::assertArrayHasKey('messages.welcome', $exposed);
        // errors.not_found does NOT match
        self::assertArrayNotHasKey('errors.not_found', $exposed);
    }

    #[Test]
    public function exposedWildcardDoesNotMatchMultipleSegments(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['js.*']);

        // js.buttons.save has 3 segments — js.* expects exactly 2
        self::assertArrayNotHasKey('js.buttons.save', $exposed);
    }

    #[Test]
    public function exposedMultipleWildcards(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['*.*.*']);

        // All 3-segment keys match
        self::assertArrayHasKey('js.buttons.save', $exposed);
        self::assertArrayHasKey('js.buttons.cancel', $exposed);
        self::assertArrayHasKey('js.errors.required', $exposed);
        // 2-segment keys do NOT match
        self::assertArrayNotHasKey('messages.welcome', $exposed);
    }

    // --- exposed: recursive wildcard (**) ---

    #[Test]
    public function exposedDoubleStarMatchesAll(): void
    {
        $translator = $this->createTranslator();
        $all = $this->loader->loadAll('en');
        $exposed = $translator->exposed(['**']);

        // Should return all translations
        foreach ($all as $key => $value) {
            self::assertArrayHasKey($key, $exposed);
        }
    }

    #[Test]
    public function exposedPrefixDoubleStarMatchesAllDescendants(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['js.**']);

        self::assertArrayHasKey('js.buttons.save', $exposed);
        self::assertArrayHasKey('js.buttons.cancel', $exposed);
        self::assertArrayHasKey('js.errors.required', $exposed);
        // Non-js keys excluded
        self::assertArrayNotHasKey('messages.welcome', $exposed);
        self::assertArrayNotHasKey('errors.not_found', $exposed);
    }

    #[Test]
    public function exposedDoubleStarMatchesMultipleDepths(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['messages.**']);

        // 2-segment: messages.welcome, messages.goodbye, etc.
        self::assertArrayHasKey('messages.welcome', $exposed);
        self::assertArrayHasKey('messages.goodbye', $exposed);
    }

    #[Test]
    public function exposedDoubleStarDoesNotMatchPrefixItself(): void
    {
        $translator = $this->createTranslator();
        // js.** should match js.X but NOT a key literally called "js"
        // Since we don't have a key "js", just verify descendants are matched
        $exposed = $translator->exposed(['js.**']);

        self::assertNotEmpty($exposed);

        foreach (array_keys($exposed) as $key) {
            self::assertStringStartsWith('js.', $key);
        }
    }

    // --- exposed: mixed patterns ---

    #[Test]
    public function exposedMixedPatternsAndPrefixes(): void
    {
        $translator = $this->createTranslator();
        $exposed = $translator->exposed(['messages.welcome', 'js.buttons.*']);

        // Exact match
        self::assertArrayHasKey('messages.welcome', $exposed);
        // Wildcard match
        self::assertArrayHasKey('js.buttons.save', $exposed);
        self::assertArrayHasKey('js.buttons.cancel', $exposed);
        // Not matched
        self::assertArrayNotHasKey('messages.goodbye', $exposed);
    }

    // --- caching ---

    #[Test]
    public function loaderCalledOncePerLanguageThenInMemory(): void
    {
        $callCount = 0;
        $realLoader = $this->loader;

        $countingLoader = new class ($callCount, $realLoader) implements LoaderInterface {
            public function __construct(private int &$count, private LoaderInterface $inner) {}

            public function loadAll(string $language): array
            {
                $this->count++;
                return $this->inner->loadAll($language);
            }
        };

        $translator = new Translator($countingLoader, $this->cache, new I18nConfig(default: 'en', supported: ['en', 'ar'], paths: [__DIR__ . '/../Fixtures/lang']));

        $translator->translate('messages.welcome', ['name' => 'A']);
        $translator->translate('messages.goodbye');
        $translator->translate('messages.welcome', ['name' => 'B']);

        self::assertSame(1, $callCount);
    }

    #[Test]
    public function psr16CacheIsUsedBetweenInstances(): void
    {
        $realLoader = $this->loader;

        $loads = new ArrayObject();
        $recordLoad = static function (string $language) use ($loads): void {
            $loads->append($language);
        };

        $countingLoader = new class ($realLoader, $recordLoad) implements LoaderInterface {
            public function __construct(private LoaderInterface $inner, private Closure $recordLoad) {}

            public function loadAll(string $language): array
            {
                ($this->recordLoad)($language);
                return $this->inner->loadAll($language);
            }
        };

        $t1 = new Translator($countingLoader, $this->cache, new I18nConfig(default: 'en', supported: ['en'], paths: [__DIR__ . '/../Fixtures/lang']));
        $t1->translate('messages.welcome', ['name' => 'A']);
        self::assertCount(1, $loads);

        // Second instance shares the same PSR-16 cache
        $t2 = new Translator($countingLoader, $this->cache, new I18nConfig(default: 'en', supported: ['en'], paths: [__DIR__ . '/../Fixtures/lang']));
        $t2->translate('messages.goodbye');
        // Loader should NOT be called again — PSR-16 cache hit
        self::assertCount(1, $loads);
    }

    #[Test]
    public function clearCacheForSpecificLanguageReloads(): void
    {
        $callCount = 0;
        $realLoader = $this->loader;

        $countingLoader = new class ($callCount, $realLoader) implements LoaderInterface {
            public function __construct(private int &$count, private LoaderInterface $inner) {}

            public function loadAll(string $language): array
            {
                $this->count++;
                return $this->inner->loadAll($language);
            }
        };

        $translator = new Translator($countingLoader, $this->cache, new I18nConfig(default: 'en', supported: ['en', 'ar'], paths: [__DIR__ . '/../Fixtures/lang']));
        $translator->translate('messages.welcome', ['name' => 'A']);
        self::assertSame(1, $callCount);

        $translator->clearCache('en');
        $translator->translate('messages.welcome', ['name' => 'B']);

        self::assertSame(2, $callCount);
    }

    #[Test]
    public function clearCacheAllReloadsAllLanguages(): void
    {
        $callCount = 0;
        $realLoader = $this->loader;

        $countingLoader = new class ($callCount, $realLoader) implements LoaderInterface {
            public function __construct(private int &$count, private LoaderInterface $inner) {}

            public function loadAll(string $language): array
            {
                $this->count++;
                return $this->inner->loadAll($language);
            }
        };

        $translator = new Translator($countingLoader, $this->cache, new I18nConfig(default: 'en', supported: ['en', 'ar'], paths: [__DIR__ . '/../Fixtures/lang']));

        $translator->translate('messages.welcome', ['name' => 'A']);
        $translator->setLocale('ar');
        $translator->translate('messages.welcome', ['name' => 'B']);
        self::assertSame(2, $callCount);

        $translator->clearCache();

        $translator->translate('messages.welcome', ['name' => 'C']);
        $translator->setLocale('en');
        $translator->translate('messages.welcome', ['name' => 'D']);

        self::assertSame(4, $callCount);
    }

    #[Test]
    public function clearCacheForNonLoadedLanguageDoesNotError(): void
    {
        $this->expectNotToPerformAssertions();

        $translator = $this->createTranslator();
        $translator->clearCache('ar');
    }

    // --- getters ---

    #[Test]
    public function getDefaultReturnsDefault(): void
    {
        $translator = $this->createTranslator(config: new I18nConfig(default: 'en'));

        self::assertSame('en', $translator->getDefault());
    }

    #[Test]
    public function getSupportedReturnsSupportedList(): void
    {
        $translator = $this->createTranslator(config: new I18nConfig(supported: ['en', 'ar', 'fr']));

        self::assertSame(['en', 'ar', 'fr'], $translator->getSupported());
    }

    #[Test]
    public function isSupportedReturnsTrueForSupported(): void
    {
        $translator = $this->createTranslator();

        self::assertTrue($translator->isSupported('en'));
        self::assertTrue($translator->isSupported('ar'));
    }

    #[Test]
    public function isSupportedReturnsFalseForUnsupported(): void
    {
        $translator = $this->createTranslator();

        self::assertFalse($translator->isSupported('fr'));
        self::assertFalse($translator->isSupported('de'));
    }

    #[Test]
    public function isSupportedIsCaseSensitive(): void
    {
        $translator = $this->createTranslator();

        self::assertFalse($translator->isSupported('EN'));
        self::assertFalse($translator->isSupported('Ar'));
    }

    // --- numbers, plurals, choices and dates ---

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        yield 'English' => ['en'];
        yield 'Arabic' => ['ar'];
        yield 'Arabic of Jordan' => ['ar_JO'];
    }

    #[Test]
    #[DataProvider('locales')]
    public function aNumberIsWrittenAsItsLocaleWritesIt(string $locale): void
    {
        $decimal = new NumberFormatter($locale, NumberFormatter::DECIMAL);
        $percent = new NumberFormatter($locale, NumberFormatter::PERCENT);

        self::assertSame($decimal->format(1234.5) . ' -', $this->say($locale, '{n, number} -', ['n' => 1234.5]));
        self::assertSame((string) $decimal->format(0), $this->say($locale, '{n, number}', ['n' => 0]));
        self::assertSame((string) $percent->format(0.25), $this->say($locale, '{n, number, percent}', ['n' => 0.25]));
    }

    #[Test]
    public function aPluralHoldsANumberBesideIt(): void
    {
        $template = '{count, plural, one {# file} other {# files}} of {all, number}';

        self::assertSame('1 file of 1,200', $this->say('en', $template, ['count' => 1, 'all' => 1200]));
        self::assertSame('2 files of 1,200', $this->say('en', $template, ['count' => 2, 'all' => 1200]));
    }

    #[Test]
    public function arabicUsesEachOfItsSixPluralForms(): void
    {
        $template = '{n, plural, zero {zero} one {one} two {two} few {few} many {many} other {other}} {n, number}';
        $digits = new NumberFormatter('ar', NumberFormatter::DECIMAL);

        foreach ([0 => 'zero', 1 => 'one', 2 => 'two', 3 => 'few', 10 => 'few', 11 => 'many', 99 => 'many', 100 => 'other', 102 => 'other', 103 => 'few'] as $number => $form) {
            self::assertSame($form . ' ' . $digits->format($number), $this->say('ar', $template, ['n' => $number]));
        }
    }

    #[Test]
    #[DataProvider('locales')]
    public function aChoiceIsMadeByAWordOrABoolean(string $locale): void
    {
        $template = '{who, select, owner {A} other {B}}{open, select, true {C} false {D} other {E}} {n, number, integer}';
        $seven = new NumberFormatter($locale, NumberFormatter::DECIMAL)->format(7);

        self::assertSame("AC {$seven}", $this->say($locale, $template, ['who' => 'owner', 'open' => true, 'n' => 7]));
        self::assertSame("BD {$seven}", $this->say($locale, $template, ['who' => 'guest', 'open' => false, 'n' => 7]));
    }

    #[Test]
    #[DataProvider('locales')]
    public function aDateAndATimeAreWrittenAsTheirLocaleWritesThem(string $locale): void
    {
        $at = new DateTimeImmutable('2026-12-13 14:05:00');
        $day = new IntlDateFormatter($locale, IntlDateFormatter::LONG, IntlDateFormatter::NONE)->format($at);
        $hour = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::SHORT)->format($at);

        foreach ([$at, $at->getTimestamp()] as $moment) {
            self::assertSame("{$day} - {$hour}", $this->say($locale, '{at, date, long} - {at, time, short}', ['at' => $moment]));
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function say(string $locale, string $template, array $params): string
    {
        $translator = $this->createTranslator(new ArrayLoader(['en' => ['m' => $template], 'ar' => ['m' => $template]]), new ArrayCache());
        $translator->setLocale($locale);

        return $translator->translate('m', $params);
    }
}
