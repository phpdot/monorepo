<?php

declare(strict_types=1);

/**
 * Definition Generator
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Generator;

use PHPdot\Container\Scope;
use PHPdot\Package\Scanner\PackageMeta;
use PHPdot\Package\Scanner\ScannedClass;

final class DefinitionGenerator
{
    private const string TRANSLATION_LOADER = 'PHPdot\\I18n\\Loader\\PhpArrayLoader';

    /**
     * Generate the container definitions file from the scan result.
     *
     * @param list<ScannedClass> $classes
     * @param array<string, PackageMeta> $packages
     *
     * @return string
     */
    public function generate(array $classes, array $packages = []): string
    {
        $lines = [];
        $lines[] = "<?php\n";
        $lines[] = $this->generateHeader();
        $lines[] = "\ndeclare(strict_types=1);\n";
        $lines[] = "\nuse PHPdot\\Container\\Definition\\ScopedDefinition;";
        $lines[] = "\nuse PHPdot\\Container\\Scope;";
        $lines[] = "\nuse Psr\\Container\\ContainerInterface;\n";
        $lines[] = "\nreturn [\n";

        $grouped = $this->groupByPackage($classes);

        foreach ($grouped as $package => $group) {
            $meta = $packages[$package] ?? null;
            $lines[] = $this->generatePackageHeader($package, $meta);

            foreach ($group as $scanned) {
                if ($scanned->scope === null) {
                    continue;
                }

                $lines[] = $this->generateClass($scanned, $scanned->scope);

                foreach ($scanned->binds as $interface) {
                    $lines[] = $this->generateBinding($scanned, $scanned->scope, $interface);
                }
            }
        }

        $lines[] = $this->generateSelfBindings();
        $lines[] = $this->generateServerListeners($classes);

        foreach ($classes as $scanned) {
            if ($scanned->class === self::TRANSLATION_LOADER && $scanned->scope !== null) {
                $lines[] = $this->generateTranslationLoader();
            }
        }
        $lines[] = "\n];\n";

        return implode('', $lines);
    }

    /**
     * Self-bindings for phpdot/package's own runtime services. Emitted on every
     * generation so apps can inject `PackageManager` and `Manifest` without
     * registering them manually. `Manifest` resolves through `PackageManager`,
     * falling back to an empty manifest when no manifest file has been written
     * yet (first install, before any rebuild).
     *
     * @return string
     */
    private function generateSelfBindings(): string
    {
        return <<<'PHP'

            /**
             * phpdot/package
             * Self-bindings — runtime access to the package manager and manifest.
             *
             * @see https://github.com/phpdot/package
             */

            \PHPdot\Package\PackageManager::class => new ScopedDefinition(
                scope: Scope::SINGLETON,
            ),

            \PHPdot\Package\Manifest::class => new ScopedDefinition(
                scope: Scope::SINGLETON,
                factory: static fn (ContainerInterface $c): \PHPdot\Package\Manifest
                    => $c->get(\PHPdot\Package\PackageManager::class)->manifest()
                        ?? new \PHPdot\Package\Manifest([], ''),
            ),

        PHP;
    }

    /**
     * The #[ServerListener] classes of every scanned package, by the event each answers: the server subscribes them,
     * so a package's listeners run without the application naming a folder. Only class names are written, so nothing
     * is loaded before the workers fork.
     *
     * @param list<ScannedClass> $classes
     *
     * @return string
     */
    private function generateServerListeners(array $classes): string
    {
        $routes = [];

        foreach ($classes as $scanned) {
            if ($scanned->listensTo !== null) {
                $routes[$scanned->listensTo][] = $scanned->class;
            }
        }

        ksort($routes);
        $entries = [];

        foreach ($routes as $event => $listeners) {
            sort($listeners);
            $entries[] = '                    ' . var_export($event, true) . ' => [' . implode(', ', array_map(static fn(string $listener): string => var_export($listener, true), $listeners)) . '],';
        }

        $list = $entries === [] ? '[]' : "[\n" . implode("\n", $entries) . "\n                ]";

        return <<<PHP

                /**
                 * phpdot/package
                 * Server listeners — every #[ServerListener] the installed packages ship, by the event it answers.
                 */

                \\PHPdot\\Contracts\\Server\\ServerListenersInterface::class => new ScopedDefinition(
                    scope: Scope::SINGLETON,
                    factory: static fn (): \\PHPdot\\Contracts\\Server\\ServerListenersInterface
                        => new \\PHPdot\\Package\\ServerListeners({$list}),
                ),

            PHP;
    }

    /**
     * The translation loader, built with the translations folders the installed packages ship
     * ahead of the application's own. Emitted only where that loader is installed, and after
     * its attribute definition, which it replaces.
     *
     * @return string
     */
    private function generateTranslationLoader(): string
    {
        return <<<'PHP'

            /**
             * phpdot/package
             * Package translations — each package's translations/<language>/*.php, read before
             * the application's own folders, so the application's text wins.
             */

            \PHPdot\I18n\Loader\PhpArrayLoader::class => new ScopedDefinition(
                scope: Scope::SINGLETON,
                factory: static fn (ContainerInterface $c): \PHPdot\I18n\Loader\PhpArrayLoader
                    => new \PHPdot\I18n\Loader\PhpArrayLoader(
                        $c->get(\PHPdot\I18n\I18nConfig::class),
                        $c->get(\PHPdot\Package\PackageManager::class)->translationPaths(),
                    ),
            ),

        PHP;
    }

    /**
     * Generate header.
     *
     * @return string
     */
    private function generateHeader(): string
    {
        $timestamp = date('c');

        return <<<PHP

            /**
             * PHPdot Container Definitions
             *
             * @generated   phpdot/package
             * @date        {$timestamp}
             * @see         https://github.com/phpdot/package
             *
             * Regenerated on every composer install/update/require/remove.
             * Do not edit — changes will be overwritten.
             */

            PHP;
    }

    /**
     * Generate package header.
     *
     * @param string $package
     * @param ?PackageMeta $meta
     *
     * @return string
     */
    private function generatePackageHeader(string $package, null|PackageMeta $meta): string
    {
        $lines = "\n    /**\n";
        $lines .= "     * {$package}\n";

        if ($meta !== null && $meta->description !== '') {
            $lines .= "     * {$meta->description}\n";
        }

        if ($meta !== null && $meta->url !== '') {
            $lines .= "     *\n";
            $lines .= "     * @see {$meta->url}\n";
        }

        $lines .= "     */\n";

        return $lines;
    }

    /**
     * Generate class.
     *
     * @param ScannedClass $scanned
     * @param Scope $classScope
     *
     * @return string
     */
    private function generateClass(ScannedClass $scanned, Scope $classScope): string
    {
        $fqcn = $this->fqcn($scanned->class);
        $scope = $this->scopeString($classScope) . ($scanned->inherit ? ', inherit: true' : '');

        if ($scanned->configName !== null) {
            return <<<PHP

                    {$fqcn}::class => new ScopedDefinition(
                        scope: {$scope},
                        factory: static fn (ContainerInterface \$c): {$fqcn}
                            => \$c->get(\\PHPdot\\Config\\Configuration::class)->dto('{$scanned->configName}', {$fqcn}::class),
                    ),

                PHP;
        }

        if ($scanned->params === []) {
            return <<<PHP

                    {$fqcn}::class => new ScopedDefinition(
                        scope: {$scope},
                    ),

                PHP;
        }

        $gets = [];

        if ($scanned->optionalParams !== []) {
            $gets[] = '            ...\PHPdot\Container\optional($c, [';

            foreach ($scanned->optionalParams as $name => $ids) {
                $entries = array_map($this->entry(...), $ids);
                $gets[] = "                '{$name}' => " . (count($entries) === 1 ? $entries[0] : '[' . implode(', ', $entries) . ']') . ',';
            }

            $gets[] = '            ]),';
        }

        foreach ($scanned->params as $name => $param) {
            $gets[] = "            {$name}: \$c->get({$this->entry($param)}),";
        }
        $getLines = implode("\n", $gets);

        return <<<PHP

                {$fqcn}::class => new ScopedDefinition(
                    scope: {$scope},
                    factory: static fn (ContainerInterface \$c): {$fqcn}
                        => new {$fqcn}(
            {$getLines}
                        ),
                    constructs: true,
                ),

            PHP;
    }

    /**
     * Generate binding.
     *
     * @param ScannedClass $scanned
     * @param Scope $classScope
     * @param string $interface
     *
     * @return string
     */
    private function generateBinding(ScannedClass $scanned, Scope $classScope, string $interface): string
    {
        $ifqcn = $this->fqcn($interface);
        $cfqcn = $this->fqcn($scanned->class);
        $scope = $this->scopeString($classScope) . ($scanned->inherit ? ', inherit: true' : '');

        return <<<PHP

                {$ifqcn}::class => new ScopedDefinition(
                    scope: {$scope},
                    factory: static fn (ContainerInterface \$c): {$ifqcn}
                        => \$c->get({$cfqcn}::class),
                ),

            PHP;
    }

    /**
     * Scope string.
     *
     * @param Scope $scope
     *
     * @return string
     */
    private function scopeString(Scope $scope): string
    {
        return match ($scope) {
            Scope::SINGLETON => 'Scope::SINGLETON',
            Scope::SCOPED => 'Scope::SCOPED',
            Scope::TRANSIENT => 'Scope::TRANSIENT',
        };
    }

    /**
     * An entry id as code: a class constant for a type, a string for a named entry.
     *
     * @param string $id
     *
     * @return string
     */
    private function entry(string $id): string
    {
        return class_exists($id) || interface_exists($id) ? $this->fqcn($id) . '::class' : var_export($id, true);
    }

    /**
     * Fqcn.
     *
     * @param string $class
     *
     * @return string
     */
    private function fqcn(string $class): string
    {
        return '\\' . ltrim($class, '\\');
    }

    /**
     * Group scanned classes by their owning package.
     *
     * @param list<ScannedClass> $classes
     *
     * @return array<string, list<ScannedClass>>
     */
    private function groupByPackage(array $classes): array
    {
        $grouped = [];

        foreach ($classes as $scanned) {
            $grouped[$scanned->package][] = $scanned;
        }

        return $grouped;
    }
}
