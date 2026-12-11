<?php

declare(strict_types=1);

/**
 * DefinitionsProvider
 *
 * Contract for #[Definitions] classes: container definitions a package builds from the
 * application's configuration, added in `load()` after the package's attributes and di.php,
 * so the application's own definitions, added after `load()`, still win.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Contract;

use PHPdot\Config\Configuration;

interface DefinitionsProvider
{
    /**
     * The definitions to add, keyed by container id.
     *
     * @param Configuration $config The application's configuration
     *
     * @return array<string, mixed>
     */
    public static function definitions(Configuration $config): array;
}
