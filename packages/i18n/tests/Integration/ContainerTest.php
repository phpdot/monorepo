<?php

declare(strict_types=1);

namespace PHPdot\I18n\Tests\Integration;

use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\singleton;

use PHPdot\Container\Testing\TestContextProvider;
use PHPdot\Contracts\I18n\LocaleAwareInterface;
use PHPdot\Contracts\I18n\MessageTranslatorInterface;
use PHPdot\I18n\I18nConfig;
use PHPdot\I18n\Tests\Fixtures\ArrayCache;
use PHPdot\I18n\Translator;
use PHPdot\Package\Generator\DefinitionGenerator;
use PHPdot\Package\Scanner\PackageScanner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

final class ContainerTest extends TestCase
{
    private string $definitions = '';

    protected function tearDown(): void
    {
        if ($this->definitions !== '' && is_file($this->definitions)) {
            unlink($this->definitions);
        }
    }

    #[Test]
    public function bothContractsResolveToTheOneTranslatorOfTheScope(): void
    {
        $classes = (new PackageScanner())->scanDirectory(\dirname(__DIR__, 2) . '/src', 'PHPdot\\I18n\\', 'phpdot/i18n');
        $this->definitions = sys_get_temp_dir() . '/phpdot-i18n-definitions-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->definitions, (new DefinitionGenerator())->generate($classes));

        $requests = new TestContextProvider();
        $container = (new ContainerBuilder())
            ->withContextProvider($requests)
            ->addDefinitionsFromFile($this->definitions)
            ->addDefinitions([
                I18nConfig::class => singleton(static fn(): I18nConfig => new I18nConfig()),
                CacheInterface::class => singleton(static fn(): ArrayCache => new ArrayCache()),
            ])
            ->build();

        $words = $container->get(MessageTranslatorInterface::class);
        $locale = $container->get(LocaleAwareInterface::class);

        self::assertInstanceOf(Translator::class, $words);
        self::assertSame($words, $locale);
        self::assertSame($words, $container->get(Translator::class));

        $requests->newContext('next-request');

        self::assertNotSame($words, $container->get(MessageTranslatorInterface::class));
    }
}
