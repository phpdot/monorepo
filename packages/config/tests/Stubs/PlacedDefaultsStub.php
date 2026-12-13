<?php

declare(strict_types=1);

/**
 * Defaults written with placeholders, as packages write `{path.base}/storage`.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Config\Tests\Stubs;

final readonly class PlacedDefaultsStub
{
    /**
     * @param string $dir
     * @param array<string, array<string, string>> $stores
     */
    public function __construct(
        public string $dir = '{database.host}/storage',
        public array $stores = ['file' => ['path' => '{database.name}/cache']],
    ) {}
}
