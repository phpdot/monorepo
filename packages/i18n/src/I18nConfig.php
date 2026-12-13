<?php

declare(strict_types=1);

/**
 * Configuration DTO for the i18n system.
 *
 * Hydrated by `phpdot/config` from the `i18n` section. Holds the default
 * language, the list of supported codes, the base paths that loaders resolve
 * against, the loader and the cache store by name, and the PSR-16 cache TTL
 * applied to compiled translation arrays.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\I18n;

use PHPdot\Container\Attribute\Config;
use PHPdot\I18n\Exception\TranslationException;

#[Config('i18n')]
final readonly class I18nConfig
{
    /**
     * The loaders a project chooses by name.
     */
    public const array LOADERS = ['php', 'json', 'chain'];

    /**
     * Immutable i18n settings: default/supported languages, translation paths, and cache TTL.
     *
     * @param string $default Default language code
     * @param list<string> $supported Supported language codes
     * @param list<string> $paths Base paths to translation files, read in order — a later path wins a duplicate key
     * @param int $ttl Cache TTL in seconds
     * @param string $loader How translation files are read: php (with the packages' translations first), json, or
     *                       chain (php, then json)
     * @param string $cacheStore The phpdot/cache store the compiled catalogues are kept in; array keeps them in each
     *                           worker's memory
     */
    public function __construct(
        public string $default = 'en',
        public array $supported = ['en'],
        public array $paths = [],
        public int $ttl = 3600,
        public string $loader = 'php',
        public string $cacheStore = 'array',
    ) {
        if (!in_array($loader, self::LOADERS, true)) {
            throw new TranslationException("config/i18n.php: the loader '{$loader}' is not one of " . implode(', ', self::LOADERS) . '.');
        }
    }
}
