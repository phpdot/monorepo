<?php

declare(strict_types=1);

/**
 * Package Info
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package;

final readonly class PackageInfo
{
    /**
     * Create the package info value object.
     *
     * @param string $name Composer package name
     * @param string $description Package description
     * @param string $url Package source URL
     * @param string $author Author formatted as "Name <email>"
     * @param array<string, string> $services class => scope string
     * @param array<string, string> $configs class => config name
     * @param array<string, string> $bindings interface => implementation
     * @param list<string>|null $definitions The ids the package's di.php binds; null when it ships none
     * @param string|null $translations The package's translations folder, relative to the vendor directory; null when it ships none
     */
    public function __construct(
        public string $name,
        public string $description,
        public string $url,
        public string $author,
        public array $services,
        public array $configs,
        public array $bindings,
        public null|array $definitions = null,
        public null|string $translations = null,
    ) {}
}
