<?php

declare(strict_types=1);

/**
 * A translation loader for tests that serves fixed catalogs and counts how often each is loaded.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\I18n\Tests\Fixtures;

use PHPdot\I18n\Loader\LoaderInterface;

final class ArrayLoader implements LoaderInterface
{
    /**
     * @var array<string, int>
     */
    public array $loads = [];

    /**
     * @param array<string, array<string, string>> $catalogs
     */
    public function __construct(
        private readonly array $catalogs,
    ) {}

    public function loadAll(string $language): array
    {
        $this->loads[$language] = ($this->loads[$language] ?? 0) + 1;

        return $this->catalogs[$language] ?? [];
    }
}
