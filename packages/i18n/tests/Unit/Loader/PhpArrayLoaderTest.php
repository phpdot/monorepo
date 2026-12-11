<?php

declare(strict_types=1);

namespace PHPdot\I18n\Tests\Unit\Loader;

use PHPdot\I18n\I18nConfig;
use PHPdot\I18n\Loader\PhpArrayLoader;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PhpArrayLoaderTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = __DIR__ . '/../../Fixtures/lang';
    }

    /**
     * @param list<string>|null $paths
     */
    private function createLoader(null|array $paths = null): PhpArrayLoader
    {
        return new PhpArrayLoader(new I18nConfig(paths: $paths ?? [$this->basePath]));
    }

    #[Test]
    public function aMessageOnlyAPackageShipsIsRead(): void
    {
        $loader = new PhpArrayLoader(new I18nConfig(paths: []), [$this->basePath]);

        self::assertSame('Goodbye!', $loader->loadAll('en')['messages.goodbye'] ?? null);
    }

    #[Test]
    public function theProjectsTextWinsOverAPackages(): void
    {
        $override = __DIR__ . '/../../Fixtures/lang_override';

        $projectLast = new PhpArrayLoader(new I18nConfig(paths: [$override]), [$this->basePath])->loadAll('en');
        $packageHasIt = new PhpArrayLoader(new I18nConfig(paths: [$this->basePath]), [$override])->loadAll('en');

        self::assertSame('Welcome back, {name}!', $projectLast['messages.welcome'] ?? null);
        self::assertSame('Goodbye!', $projectLast['messages.goodbye'] ?? null, 'what the project does not say stays the package\'s');
        self::assertSame('Welcome, {name}!', $packageHasIt['messages.welcome'] ?? null);
        self::assertSame('Added by the later path', $packageHasIt['messages.only_here'] ?? null);
    }

    #[Test]
    public function aPackageWithoutTheLanguageIsPassedOver(): void
    {
        $loader = new PhpArrayLoader(new I18nConfig(paths: [$this->basePath]), [__DIR__ . '/../../Fixtures/lang_override', '/nonexistent/translations']);

        self::assertSame($this->createLoader()->loadAll('ar'), $loader->loadAll('ar'));
    }

    #[Test]
    public function loadsEnglishMessagesWithPrefixedKeys(): void
    {
        $loader = $this->createLoader();
        $translations = $loader->loadAll('en');

        self::assertArrayHasKey('messages.welcome', $translations);
        self::assertSame('Welcome, {name}!', $translations['messages.welcome']);
        self::assertArrayHasKey('messages.goodbye', $translations);
    }

    #[Test]
    public function loadsEnglishErrorsWithPrefixedKeys(): void
    {
        $loader = $this->createLoader();
        $translations = $loader->loadAll('en');

        self::assertArrayHasKey('errors.not_found', $translations);
        self::assertSame('Page not found', $translations['errors.not_found']);
        self::assertArrayHasKey('errors.forbidden', $translations);
    }

    #[Test]
    public function loadsJsTranslationsWithDottedKeys(): void
    {
        $loader = $this->createLoader();
        $translations = $loader->loadAll('en');

        self::assertArrayHasKey('js.buttons.save', $translations);
        self::assertSame('Save', $translations['js.buttons.save']);
        self::assertArrayHasKey('js.errors.required', $translations);
    }

    #[Test]
    public function mergesMultipleFilesForOneLanguage(): void
    {
        $loader = $this->createLoader();
        $translations = $loader->loadAll('en');

        self::assertArrayHasKey('messages.welcome', $translations);
        self::assertArrayHasKey('errors.not_found', $translations);
        self::assertArrayHasKey('js.buttons.save', $translations);
    }

    #[Test]
    public function loadsArabicTranslations(): void
    {
        $loader = $this->createLoader();
        $translations = $loader->loadAll('ar');

        self::assertArrayHasKey('messages.welcome', $translations);
        self::assertSame('مرحباً {name}!', $translations['messages.welcome']);
    }

    #[Test]
    public function arabicHasFewerKeysThanEnglish(): void
    {
        $loader = $this->createLoader();
        $en = $loader->loadAll('en');
        $ar = $loader->loadAll('ar');

        self::assertGreaterThan(count($ar), count($en));
    }

    #[Test]
    public function returnsEmptyForNonExistentLanguage(): void
    {
        $loader = $this->createLoader();

        self::assertSame([], $loader->loadAll('fr'));
    }

    #[Test]
    public function returnsEmptyForNonExistentBasePath(): void
    {
        $loader = $this->createLoader(['/non/existent/path']);

        self::assertSame([], $loader->loadAll('en'));
    }

    #[Test]
    public function returnsEmptyWhenNoPathsAreConfigured(): void
    {
        $loader = $this->createLoader([]);

        self::assertSame([], $loader->loadAll('en'));
    }

    #[Test]
    public function keysAreSorted(): void
    {
        $loader = $this->createLoader();
        $translations = $loader->loadAll('en');

        $keys = array_keys($translations);
        $sorted = $keys;
        sort($sorted);

        self::assertSame($sorted, $keys);
    }

    #[Test]
    public function allValuesAreStrings(): void
    {
        $loader = $this->createLoader();
        $translations = $loader->loadAll('en');

        self::assertSame([
            'errors.forbidden' => 'Access denied',
            'errors.not_found' => 'Page not found',
            'js.buttons.cancel' => 'Cancel',
            'js.buttons.save' => 'Save',
            'js.errors.required' => '{field} is required',
            'messages.goodbye' => 'Goodbye!',
            'messages.greeting' => 'Hello from {_region_, select, JO {Jordan} SA {Saudi Arabia} other {the world}}!',
            'messages.items' => '{count, plural, one {# item} other {# items}}',
            'messages.welcome' => 'Welcome, {name}!',
        ], $translations);
    }

    #[Test]
    public function skipsFileThatDoesNotReturnArray(): void
    {
        $loader = $this->createLoader([__DIR__ . '/../../Fixtures/lang_bad']);
        $translations = $loader->loadAll('en');

        // valid.php returns array, bad_return.php returns null — should be skipped
        self::assertArrayHasKey('valid.hello', $translations);
        self::assertSame('Hello!', $translations['valid.hello']);
        // No crash from bad_return.php
    }

    #[Test]
    public function flattensNestedArraysOntoDottedKeys(): void
    {
        $translations = $this->nested();

        self::assertSame('Save', $translations['nested.buttons.save']);
        self::assertSame('Are you sure?', $translations['nested.buttons.confirm.title']);
    }

    #[Test]
    public function flattensNumericKeys(): void
    {
        $translations = $this->nested();

        self::assertSame('Not found', $translations['nested.404']);
    }

    #[Test]
    public function keepsKeysThatAlreadyContainDots(): void
    {
        $translations = $this->nested();

        self::assertSame('Mixed depth in one file', $translations['nested.already.dotted']);
    }

    #[Test]
    public function dropsLeavesThatAreNotStrings(): void
    {
        $translations = $this->nested();

        self::assertArrayNotHasKey('nested.not_a_template', $translations);
        self::assertArrayNotHasKey('nested.empty_branch', $translations);
    }

    #[Test]
    public function readsEveryConfiguredPath(): void
    {
        $translations = $this->layered();

        self::assertArrayHasKey('errors.not_found', $translations);
        self::assertSame('Added by the later path', $translations['messages.only_here']);
    }

    #[Test]
    public function laterPathWinsOnADuplicateKey(): void
    {
        $translations = $this->layered();

        self::assertSame('Welcome back, {name}!', $translations['messages.welcome']);
        // Untouched by the override file, so the earlier path still supplies it.
        self::assertSame('Goodbye!', $translations['messages.goodbye']);
    }

    /**
     * @return array<string, string>
     */
    private function nested(): array
    {
        return $this->createLoader([__DIR__ . '/../../Fixtures/lang_nested'])->loadAll('en');
    }

    /**
     * @return array<string, string>
     */
    private function layered(): array
    {
        return $this->createLoader([
            $this->basePath,
            __DIR__ . '/../../Fixtures/lang_override',
        ])->loadAll('en');
    }
}
