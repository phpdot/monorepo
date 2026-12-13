<?php

declare(strict_types=1);

/**
 * A package's one provider of container definitions that depend on configuration (a name, a connection, a value),
 * marked with #[Definitions]. The application's own definitions, added after every provider, still win.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Package;

use PHPdot\Contracts\Config\ConfigurationInterface;

interface DefinitionsProviderInterface
{
    /**
     * The definitions to add, keyed by container id.
     *
     * @param ConfigurationInterface $config The application's configuration
     * @param ManifestInterface $manifest What the package manifest knows
     *
     * @return array<string, mixed>
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array;
}
