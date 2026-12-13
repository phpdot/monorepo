<?php

declare(strict_types=1);

/**
 * config/cache.php: the named stores and which one is the default, as Laravel's `cache.stores`.
 *
 * A feature that keeps data names its store in its own config (iam's sign-in cutoff, mcp's sessions), so moving it
 * to Redis is a change of that name, not of code.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cache\Config;

use PHPdot\Cache\StoreInterface;
use PHPdot\Container\Attribute\Config;

#[Config('cache')]
final readonly class CacheConfig
{
    /**
     * The drivers a store may name.
     */
    public const array DRIVERS = ['array', 'file', 'redis', 'apcu', 'null'];

    /**
     * @param string $default The store used when a feature names none
     * @param array<string, array<string, mixed>> $stores Each store: its `driver` (array, file, redis, apcu, null) and
     *                                                    that driver's settings (`path`; `connection`, `prefix`)
     */
    public function __construct(
        public string $default = 'file',
        public array $stores = [
            'array' => ['driver' => 'array'],
            'file' => ['driver' => 'file', 'path' => '{path.base}/storage/cache/data'],
            'null' => ['driver' => 'null'],
        ],
    ) {}

    /**
     * The container id a feature asks for to get a store: the default's is StoreInterface itself.
     *
     * @param string|null $name The store's name; null for the default
     *
     * @return string
     */
    public static function id(string|null $name): string
    {
        return $name === null ? StoreInterface::class : 'cache.' . $name;
    }
}
