<?php

declare(strict_types=1);

/**
 * Scanned Class
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Scanner;

use PHPdot\Container\Scope;

final readonly class ScannedClass
{
    /**
     * Create the scanned-class value object.
     *
     * @param class-string $class Fully qualified class name
     * @param Scope|null $scope Container scope, or null for a non-service (e.g. install-hook-only) class
     * @param array<string, string> $params Required constructor params as name => entry id: the #[Inject] name, or the type
     * @param list<class-string> $binds Interface FQCNs from #[Binds]
     * @param string|null $configName Config file name from #[Config], or null
     * @param string $package Composer package name
     * @param array<string, string> $paramDescriptions Parameter name => PHPDoc description
     * @param bool $installHook Whether the class is an #[InstallHook] handler
     * @param bool $inherit Whether #[Scoped] asks child execution units to read the ancestor's instance
     * @param bool $definitions Whether the class is a #[Definitions] provider
     * @param array<string, non-empty-list<string>> $optionalParams Optional constructor params as name => the entry ids that may fill it
     * @param class-string|null $listensTo The lifecycle event a #[ServerListener] answers, null for any other class
     * @param list<string> $replaces The ids a #[Definitions] provider declares it replaces
     * @param list<class-string> $attributes The attributes the class carries, by name
     * @param bool $discovery Whether the class is a DiscoveryInterface that `optimize` runs
     */
    public function __construct(
        public string $class,
        public null|Scope $scope,
        public array $params,
        public array $binds,
        public null|string $configName,
        public string $package,
        public array $paramDescriptions = [],
        public bool $installHook = false,
        public bool $inherit = false,
        public bool $definitions = false,
        public array $optionalParams = [],
        public null|string $listensTo = null,
        public array $replaces = [],
        public array $attributes = [],
        public bool $discovery = false,
    ) {}
}
