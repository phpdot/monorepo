<?php

declare(strict_types=1);

/**
 * The language list config/i18n.php gives (a project with its own list binds LanguagesInterface over it), the loader
 * config/i18n.php names, reading the installed packages' translations before the project's own, and the
 * translator over the cache store it names (array: each worker keeps its own catalogues).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\I18n;

use PHPdot\Cache\Config\CacheConfig;

use function PHPdot\Container\scoped;
use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\I18n\LanguagesInterface;
use PHPdot\Contracts\I18n\LocaleAwareInterface;
use PHPdot\Contracts\I18n\MessageTranslatorInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\I18n\Exception\TranslationException;
use PHPdot\I18n\Loader\ChainLoader;
use PHPdot\I18n\Loader\JsonLoader;
use PHPdot\I18n\Loader\LoaderInterface;
use PHPdot\I18n\Loader\PhpArrayLoader;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;

#[Definitions]
final class I18nDefinitions implements DefinitionsProviderInterface
{
    /**
     * @throws TranslationException When phpdot/cache is not installed, or holds no store by the configured name
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $i18n = $config->dto('i18n', I18nConfig::class);
        $packages = $manifest->translationPaths();

        if (!class_exists(CacheConfig::class)) {
            throw new TranslationException('The translator keeps its catalogues in a phpdot/cache store; install phpdot/cache.');
        }

        if (!array_key_exists($i18n->cacheStore, $config->dto('cache', CacheConfig::class)->stores)) {
            throw new TranslationException("config/i18n.php names the cache store '{$i18n->cacheStore}', which config/cache.php does not define.");
        }

        $store = CacheConfig::id($i18n->cacheStore);

        return [
            LanguagesInterface::class => singleton(static fn(): LanguagesInterface => new ConfigLanguages($i18n)),
            LoaderInterface::class => singleton(static fn(): LoaderInterface => match ($i18n->loader) {
                'json' => new JsonLoader($i18n),
                'chain' => new ChainLoader([new PhpArrayLoader($i18n, $packages), new JsonLoader($i18n)]),
                default => new PhpArrayLoader($i18n, $packages),
            }),
            Translator::class => scoped(static function (ContainerInterface $c) use ($i18n, $store): Translator {
                $loader = $c->get(LoaderInterface::class);
                $cache = $c->get($store);
                $languages = $c->get(LanguagesInterface::class);

                if (!$loader instanceof LoaderInterface || !$cache instanceof CacheInterface || !$languages instanceof LanguagesInterface) {
                    throw new TranslationException("The container did not yield the translation loader, the cache store '{$store}' and the language list.");
                }

                return new Translator($loader, $cache, $i18n, $languages);
            }, inherit: true),
            MessageTranslatorInterface::class => scoped(static fn(ContainerInterface $c): MessageTranslatorInterface => self::translator($c), inherit: true),
            LocaleAwareInterface::class => scoped(static fn(ContainerInterface $c): LocaleAwareInterface => self::translator($c), inherit: true),
        ];
    }

    private static function translator(ContainerInterface $container): Translator
    {
        $translator = $container->get(Translator::class);

        return $translator instanceof Translator ? $translator : throw new TranslationException('The container entry ' . Translator::class . ' is not the translator.');
    }
}
