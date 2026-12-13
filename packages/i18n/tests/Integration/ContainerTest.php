<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\I18n\Tests\Integration;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Testing\TestContextProvider;
use PHPdot\Contracts\I18n\LocaleAwareInterface;
use PHPdot\Contracts\I18n\MessageTranslatorInterface;
use PHPdot\I18n\Exception\TranslationException;
use PHPdot\I18n\I18nDefinitions;
use PHPdot\I18n\Loader\ChainLoader;
use PHPdot\I18n\Loader\JsonLoader;
use PHPdot\I18n\Loader\LoaderInterface;
use PHPdot\I18n\Loader\PhpArrayLoader;
use PHPdot\I18n\Tests\Fixtures\ArrayCache;
use PHPdot\I18n\Translator;
use PHPdot\Package\PackageManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ContainerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_i18n_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function bothContractsResolveToTheOneTranslatorOfTheScopeOverTheNamedStore(): void
    {
        $requests = new TestContextProvider();
        $cache = new ArrayCache();
        $container = new ContainerBuilder()
            ->withContextProvider($requests)
            ->addDefinitions([...$this->definitions([]), 'cache.array' => $cache])
            ->build();

        $words = $container->get(MessageTranslatorInterface::class);
        $locale = $container->get(LocaleAwareInterface::class);

        self::assertInstanceOf(Translator::class, $words);
        self::assertSame($words, $locale);
        self::assertSame($words, $container->get(Translator::class));

        $requests->newContext('next-request');

        self::assertNotSame($words, $container->get(MessageTranslatorInterface::class));
    }

    /**
     * @param class-string<LoaderInterface> $expected
     */
    #[Test]
    #[TestWith(['php', PhpArrayLoader::class])]
    #[TestWith(['json', JsonLoader::class])]
    #[TestWith(['chain', ChainLoader::class])]
    public function theLoaderIsChosenByName(string $name, string $expected): void
    {
        $container = new ContainerBuilder()->addDefinitions($this->definitions(['loader' => $name]))->build();

        self::assertInstanceOf($expected, $container->get(LoaderInterface::class));
    }

    #[Test]
    public function aLoaderNotOfferedStopsTheBoot(): void
    {
        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('php, json, chain');

        $this->definitions(['loader' => 'yaml']);
    }

    #[Test]
    public function aCacheStoreTheProjectDoesNotDefineStopsTheBoot(): void
    {
        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage("names the cache store 'shared', which config/cache.php does not define");

        $this->definitions(['cacheStore' => 'shared']);
    }

    /**
     * @param array<string, mixed> $i18n
     *
     * @return array<string, mixed>
     */
    private function definitions(array $i18n): array
    {
        file_put_contents($this->dir . '/i18n.php', '<?php return ' . var_export($i18n, true) . ';');

        return I18nDefinitions::definitions(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest());
    }
}
