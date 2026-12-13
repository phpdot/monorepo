<?php

declare(strict_types=1);

/**
 * One scan a package runs over the project's folders (its routes, listeners, commands, permissions). `optimize`
 * writes what it finds to a file its provider reads instead of scanning; without the file, the provider scans. A
 * discovery is built with no arguments and finds plain values only (strings, ints, arrays of them), which a PHP file
 * can hold.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Package;

use PHPdot\Contracts\Config\ConfigurationInterface;

interface DiscoveryInterface
{
    /**
     * The name its result is kept under, prefixed by the package (`routing.providers`); `ManifestInterface::cached()`
     * reads it back by this name.
     *
     * @return string
     */
    public function name(): string;

    /**
     * Scan, and say what was found as plain values.
     *
     * @param ConfigurationInterface $config The application's configuration, which names the folders
     * @param ManifestInterface $manifest What the package manifest knows
     *
     * @return array<mixed>
     */
    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array;
}
