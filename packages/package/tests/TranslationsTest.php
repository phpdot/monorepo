<?php

declare(strict_types=1);

/**
 * A package may ship translations/<language>/*.php at its root. The folder is recorded when the
 * manifest is built and handed to the translation loader before the application's own folders,
 * so the application's text wins.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\singleton;

use PHPdot\I18n\I18nConfig;
use PHPdot\I18n\Loader\LoaderInterface;
use PHPdot\I18n\Loader\PhpArrayLoader;
use PHPdot\Package\Cli\Command\ListCommand;
use PHPdot\Package\Cli\Command\ShowCommand;
use PHPdot\Package\PackageManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

final class TranslationsTest extends TestCase
{
    private string $basePath;

    /** @var list<array<string, mixed>> */
    private array $installed = [];

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/phpdot_translations_' . uniqid();

        mkdir($this->basePath . '/vendor/composer', 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->basePath));
    }

    #[Test]
    public function aPackageWithoutTheFolderContributesNone(): void
    {
        $this->package('acme/plain', null);
        $this->package('acme/words', ['en' => ['words' => ['hello' => 'Hello']]]);

        $manager = $this->rebuilt();

        self::assertSame([$this->vendor() . '/acme/words/translations'], $manager->translationPaths());
        self::assertSame('acme/words/translations', $this->recorded($manager, 'acme/words'));
    }

    #[Test]
    public function theFoldersComeInPackageNameOrder(): void
    {
        $this->package('acme/zulu', ['en' => ['zulu' => ['a' => 'A']]]);
        $this->package('acme/alpha', ['en' => ['alpha' => ['a' => 'A']]]);

        self::assertSame(
            [$this->vendor() . '/acme/alpha/translations', $this->vendor() . '/acme/zulu/translations'],
            $this->rebuilt()->translationPaths(),
        );
    }

    #[Test]
    public function aPackageThatDoesNotKnowTheContainerOrIsExcludedIsNeverRead(): void
    {
        $this->package('acme/foreign', ['en' => ['foreign' => ['a' => 'A']]], container: false);
        $this->package('acme/left-out', ['en' => ['out' => ['a' => 'A']]]);
        file_put_contents($this->basePath . '/composer.json', json_encode(['extra' => ['phpdot' => ['exclude' => ['acme/left-out']]]], JSON_THROW_ON_ERROR));

        self::assertSame([], $this->rebuilt()->translationPaths());
    }

    #[Test]
    public function thePathIsKeptRelativeSoAnAppMayMoveAfterItIsBuilt(): void
    {
        $this->package('acme/words', ['en' => ['words' => ['hello' => 'Hello']]]);
        $this->rebuilt();

        $moved = $this->basePath . '_moved';
        rename($this->basePath, $moved);
        $this->basePath = $moved;

        self::assertSame([$this->vendor() . '/acme/words/translations'], new PackageManager($moved)->translationPaths());
    }

    #[Test]
    public function aFolderThatVanishedSinceTheRebuildIsNamed(): void
    {
        $this->package('acme/words', ['en' => ['words' => ['hello' => 'Hello']]]);
        $manager = $this->rebuilt();
        exec('rm -rf ' . escapeshellarg($this->basePath . '/vendor/acme/words/translations'));

        try {
            $manager->translationPaths();
            self::fail('A missing translations folder was skipped silently.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('acme/words', $failure->getMessage());
            self::assertStringContainsString('Rebuild the manifest', $failure->getMessage());
        }
    }

    #[Test]
    public function aManifestBuiltBeforeTranslationsWereRecordedStillLoads(): void
    {
        $this->package('acme/words', ['en' => ['words' => ['hello' => 'Hello']]]);
        $manager = $this->rebuilt();
        $path = $manager->manifestPath();
        $old = preg_replace("/^\\s*'translations' => .*\\n/m", '', (string) file_get_contents($path));
        file_put_contents($path, $old);

        self::assertStringNotContainsString("'translations'", (string) $old);
        self::assertSame([], $manager->translationPaths());
        self::assertNull($manager->manifest()?->packages['acme/words']->translations);
    }

    #[Test]
    public function theLoaderOfTheContainerReadsThePackagesFirstAndTheApplicationWins(): void
    {
        $this->package('acme/words', ['en' => ['words' => ['hello' => 'Hello', 'bye' => 'Goodbye']], 'ar' => ['words' => ['hello' => 'مرحبا']]]);
        $this->translator();
        mkdir($this->basePath . '/lang/en', 0o755, true);
        file_put_contents($this->basePath . '/lang/en/words.php', "<?php\n\nreturn ['hello' => 'Hi there'];\n");

        $manager = $this->rebuilt();
        $builder = $manager->load(new ContainerBuilder(), $this->config());
        $builder->addDefinitions([
            PackageManager::class => singleton(static fn(): PackageManager => $manager),
            I18nConfig::class => singleton(fn(): I18nConfig => new I18nConfig(paths: [$this->basePath . '/lang'])),
        ]);
        $loader = $builder->build()->get(LoaderInterface::class);

        self::assertInstanceOf(PhpArrayLoader::class, $loader);
        self::assertSame(['words.bye' => 'Goodbye', 'words.hello' => 'Hi there'], $loader->loadAll('en'));
        self::assertSame(['words.hello' => 'مرحبا'], $loader->loadAll('ar'));
    }

    #[Test]
    public function whereTheTranslatorIsNotInstalledNothingIsDefinedForIt(): void
    {
        $this->package('acme/words', ['en' => ['words' => ['hello' => 'Hello']]]);

        $manager = $this->rebuilt();

        self::assertStringNotContainsString('I18n', (string) file_get_contents($manager->definitionsPath()));
    }

    #[Test]
    public function theCommandsShowWhichPackagesShipTranslations(): void
    {
        $this->package('acme/words', ['en' => ['words' => ['hello' => 'Hello']]]);
        $this->package('acme/silent', null, di: true);
        $manager = $this->rebuilt();

        $list = new CommandTester(new ListCommand($manager));
        $list->execute([]);
        $show = new CommandTester(new ShowCommand($manager));
        $show->execute(['package' => 'acme/words']);
        $silent = new CommandTester(new ShowCommand($manager));
        $silent->execute(['package' => 'acme/silent']);

        self::assertMatchesRegularExpression('/\|\s+di\s+\|\s+Translations\s+\|/', $list->getDisplay());
        self::assertMatchesRegularExpression('#acme/words\s+\|.*\|\s+yes\s+\|#', $list->getDisplay());
        self::assertStringContainsString('translations: acme/words/translations', $show->getDisplay());
        self::assertStringContainsString('translations: absent', $silent->getDisplay());
    }

    private function vendor(): string
    {
        return (string) realpath($this->basePath . '/vendor');
    }

    private function recorded(PackageManager $manager, string $package): string|null
    {
        return $manager->manifest()?->packages[$package]->translations;
    }

    private function rebuilt(): PackageManager
    {
        file_put_contents(
            $this->basePath . '/vendor/composer/installed.json',
            json_encode(['packages' => $this->installed], JSON_THROW_ON_ERROR),
        );

        $manager = new PackageManager($this->basePath);
        $manager->rebuild();

        return $manager;
    }

    /**
     * @param array<string, array<string, array<string, string>>>|null $translations language => file => key => text
     */
    private function package(string $name, array|null $translations, bool $container = true, bool $di = false): void
    {
        $root = $this->basePath . '/vendor/' . $name;
        mkdir($root, 0o755, true);

        foreach ($translations ?? [] as $language => $files) {
            mkdir($root . '/translations/' . $language, 0o755, true);

            foreach ($files as $file => $entries) {
                file_put_contents($root . '/translations/' . $language . '/' . $file . '.php', "<?php\n\nreturn " . var_export($entries, true) . ";\n");
            }
        }

        if ($di) {
            file_put_contents($root . '/di.php', "<?php\n\nreturn [];\n");
        }

        $this->installed[] = [
            'name' => $name,
            'install-path' => '../' . $name,
            'require-dev' => $container ? ['phpdot/container' => '^0.7'] : [],
            'autoload' => ['psr-4' => []],
        ];
    }

    private function translator(): void
    {
        $root = $this->basePath . '/vendor/phpdot/i18n';
        mkdir($root, 0o755, true);
        symlink(dirname((string) new ReflectionClass(PhpArrayLoader::class)->getFileName(), 2), $root . '/src');

        $this->installed[] = [
            'name' => 'phpdot/i18n',
            'install-path' => '../phpdot/i18n',
            'require-dev' => ['phpdot/container' => '^0.7'],
            'autoload' => ['psr-4' => ['PHPdot\\I18n\\' => 'src']],
        ];
    }

    private function config(): Configuration
    {
        if (!is_dir($this->basePath . '/config')) {
            mkdir($this->basePath . '/config', 0o755, true);
        }

        return new Configuration($this->basePath . '/config');
    }
}
