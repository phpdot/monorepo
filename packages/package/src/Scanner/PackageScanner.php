<?php

declare(strict_types=1);

/**
 * Package Scanner
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Scanner;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Config;
use PHPdot\Container\Attribute\Inject;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Container\Attribute\Transient;
use PHPdot\Container\Scope;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\DiscoveryInterface;
use PHPdot\Package\Attribute\InstallHook;
use PHPdot\Package\Contract\InstallHandler;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;
use Throwable;

final class PackageScanner
{
    private const string CONTAINER_PACKAGE = 'phpdot/container';

    /**
     * The definitions file a package may ship at its root.
     */
    private const string DI_FILE = 'di.php';

    private const string TRANSLATIONS_DIR = 'translations';

    /**
     * The server's listener attribute, named rather than imported: phpdot/package does not depend on phpdot/server.
     */
    private const string SERVER_LISTENER = 'PHPdot\\Server\\Attribute\\ServerListener';

    /**
     * Scan all installed packages for discoverable classes.
     *
     * @param list<string> $exclude Package names to skip
     * @param string $vendorPath
     *
     * @return ScanResult
     */
    public function scan(string $vendorPath, array $exclude = []): ScanResult
    {
        $installedPath = $vendorPath . '/composer/installed.json';

        if (!is_file($installedPath)) {
            return new ScanResult([], []);
        }

        $content = file_get_contents($installedPath);

        if ($content === false) {
            return new ScanResult([], []);
        }

        /**
         * @var array<string, mixed> $installed
         */
        $installed = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        /**
         * @var list<array<string, mixed>> $packages
         */
        $packages = isset($installed['packages']) && is_array($installed['packages'])
            ? $installed['packages']
            : [];

        $results = [];
        $packagesMeta = [];
        $translations = [];

        foreach ($packages as $meta) {
            $name = $meta['name'] ?? null;
            if (!is_string($name)) {
                continue;
            }

            if ($name === self::CONTAINER_PACKAGE) {
                continue;
            }

            if (in_array($name, $exclude, true)) {
                continue;
            }

            $require = is_array($meta['require'] ?? null) ? $meta['require'] : [];
            $requireDev = is_array($meta['require-dev'] ?? null) ? $meta['require-dev'] : [];

            if (!isset($require[self::CONTAINER_PACKAGE]) && !isset($requireDev[self::CONTAINER_PACKAGE])) {
                continue;
            }

            $installPath = $meta['install-path'] ?? null;
            $absolutePath = is_string($installPath) ? realpath($vendorPath . '/composer/' . $installPath) : false;

            $packagesMeta[$name] = $this->extractMeta($name, $meta, $absolutePath === false ? '' : $absolutePath);

            if ($absolutePath === false) {
                continue;
            }

            if (is_file($absolutePath . '/' . self::DI_FILE)) {
                throw new RuntimeException("Package '{$name}' ships a di.php, which is no longer read: bind through #[Binds] or a #[Definitions] provider.");
            }

            if (is_dir($absolutePath . '/' . self::TRANSLATIONS_DIR)) {
                $translations[$name] = $absolutePath . '/' . self::TRANSLATIONS_DIR;
            }

            $autoload = $meta['autoload'] ?? [];
            if (!is_array($autoload)) {
                continue;
            }

            $psr4 = $autoload['psr-4'] ?? [];
            if (!is_array($psr4)) {
                continue;
            }

            foreach ($psr4 as $namespace => $srcDir) {
                if (!is_string($namespace) || !is_string($srcDir)) {
                    continue;
                }

                $fullSrcDir = $absolutePath . '/' . trim($srcDir, '/');

                if (!is_dir($fullSrcDir)) {
                    continue;
                }

                $scanned = $this->scanDirectory($fullSrcDir, $namespace, $name);
                $results = [...$results, ...$scanned];
            }
        }

        ksort($translations);

        $this->refuseSharedBindings($results);

        return new ScanResult($results, $packagesMeta, $translations);
    }

    /**
     * Scan one package's source directory for classes. A class that cannot be loaded, such as
     * a bridge to an optional package that is not installed, is left out.
     *
     * @param string $directory
     * @param string $package
     * @param string $namespace
     *
     * @return list<ScannedClass>
     */
    public function scanDirectory(string $directory, string $namespace, string $package): array
    {
        $files = $this->findPhpFiles($directory);
        $results = [];

        foreach ($files as $file) {
            $class = $this->resolveClassName($file, $directory, $namespace);

            if ($class === null) {
                continue;
            }

            try {
                if (!class_exists($class)) {
                    continue;
                }
            } catch (Throwable) {
                continue;
            }

            $scanned = $this->scanClass($class, $package);

            if ($scanned !== null) {
                $results[] = $scanned;
            }
        }

        return $results;
    }

    /**
     * Scan one class for scope and binding attributes.
     *
     * @param class-string $class
     * @param string $package
     *
     * @return ?ScannedClass
     */
    private function scanClass(string $class, string $package): null|ScannedClass
    {
        $ref = new ReflectionClass($class);

        if ($ref->isAbstract() || $ref->isInterface() || $ref->isTrait() || $ref->isEnum()) {
            if ($ref->getAttributes(self::SERVER_LISTENER) !== []) {
                throw new RuntimeException("{$class} is a #[ServerListener] but cannot be built: a listener is a concrete class.");
            }

            return null;
        }

        $scope = $this->resolveScope($ref);

        $installHook = $ref->getAttributes(InstallHook::class) !== []
            && $ref->implementsInterface(InstallHandler::class);

        $marks = $ref->getAttributes(Definitions::class);
        $definitions = $marks !== [] && $ref->implementsInterface(DefinitionsProviderInterface::class);
        $replaces = $definitions ? $marks[0]->newInstance()->replaces : [];
        $discovery = $ref->implementsInterface(DiscoveryInterface::class) && $ref->isInstantiable();

        $binds = [];
        foreach ($ref->getAttributes(Binds::class) as $attr) {
            $binds[] = $attr->newInstance()->interface;
        }

        if ($binds !== [] && $scope === null) {
            throw new RuntimeException(sprintf(
                '%s binds %s but has no scope attribute: give it #[Singleton], #[Scoped] or #[Transient]; no scope is chosen for it.',
                $class,
                implode(', ', $binds),
            ));
        }

        $listensTo = $ref->getAttributes(self::SERVER_LISTENER) !== [] && class_exists(self::SERVER_LISTENER)
            ? $this->eventOf($ref)
            : null;

        $attributes = array_values(array_unique(array_map(static fn(\ReflectionAttribute $attribute): string => $attribute->getName(), $ref->getAttributes())));

        if ($scope === null && !$installHook && !$definitions && !$discovery && $listensTo === null && $attributes === []) {
            return null;
        }

        $params = $this->resolveParams($ref);

        $configAttrs = $ref->getAttributes(Config::class);
        $configName = $configAttrs !== [] ? $configAttrs[0]->newInstance()->name : null;

        $paramDescriptions = $configName !== null ? $this->parseParamDescriptions($ref) : [];

        return new ScannedClass(
            class: $class,
            scope: $scope,
            params: $params,
            binds: $binds,
            configName: $configName,
            package: $package,
            installHook: $installHook,
            paramDescriptions: $paramDescriptions,
            inherit: $scope === Scope::SCOPED && $this->inherits($ref),
            definitions: $definitions,
            replaces: $replaces,
            optionalParams: $configName === null ? $this->resolveOptionalParams($ref) : [],
            listensTo: $listensTo,
            attributes: $attributes,
            discovery: $discovery,
        );
    }

    /**
     * Two classes that bind the same id leave the winner to the order of the scan: the build stops and names both.
     *
     * @param list<ScannedClass> $classes
     *
     * @throws RuntimeException When an id is bound by more than one class
     *
     * @return void
     */
    private function refuseSharedBindings(array $classes): void
    {
        $owners = [];

        foreach ($classes as $scanned) {
            foreach ($scanned->binds as $interface) {
                $owners[$interface][] = "{$scanned->class} ({$scanned->package})";
            }
        }

        $shared = array_filter($owners, static fn(array $classes): bool => count($classes) > 1);

        if ($shared === []) {
            return;
        }

        $lines = [];

        foreach ($shared as $interface => $classes) {
            $lines[] = $interface . ' is bound by ' . implode(' and ', $classes);
        }

        throw new RuntimeException('One id, one #[Binds]: ' . implode('; ', $lines) . '. Keep the binding in the package that owns it.');
    }

    /**
     * The lifecycle event a #[ServerListener] answers: the class its __invoke takes. A listener is only kept when the
     * server is installed (the attribute class exists), so its event class must load too.
     *
     * @param ReflectionClass<object> $ref
     *
     * @throws RuntimeException When __invoke takes no event class, or one that does not load
     *
     * @return class-string
     */
    private function eventOf(ReflectionClass $ref): string
    {
        $type = $ref->hasMethod('__invoke') ? ($ref->getMethod('__invoke')->getParameters()[0] ?? null)?->getType() : null;

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            throw new RuntimeException("{$ref->getName()} is a #[ServerListener] without __invoke(SomeLifecycleEvent \$event).");
        }

        if (!class_exists($type->getName())) {
            throw new RuntimeException("{$ref->getName()} is a #[ServerListener] whose event {$type->getName()} does not load.");
        }

        /**
         * @var class-string $event
         */
        $event = $type->getName();

        return $event;
    }

    /**
     * @param ReflectionClass<object> $ref
     */
    private function inherits(ReflectionClass $ref): bool
    {
        $attributes = $ref->getAttributes(Scoped::class);

        return $attributes !== [] && $attributes[0]->newInstance()->inherit;
    }

    /**
     * Resolve the container scope from a class's attributes.
     *
     * @param ReflectionClass<object> $ref
     *
     * @return ?Scope
     */
    private function resolveScope(ReflectionClass $ref): null|Scope
    {
        if ($ref->getAttributes(Singleton::class) !== []) {
            return Scope::SINGLETON;
        }

        if ($ref->getAttributes(Scoped::class) !== []) {
            return Scope::SCOPED;
        }

        if ($ref->getAttributes(Transient::class) !== []) {
            return Scope::TRANSIENT;
        }

        if ($ref->getAttributes(Config::class) !== []) {
            return Scope::SINGLETON;
        }

        return null;
    }

    /**
     * Required constructor params as name => entry id: the #[Inject] name, or the type. Builtin and union params
     * nobody named are skipped; the generator emits named arguments, so a skipped param never shifts the others.
     *
     * @param ReflectionClass<object> $ref
     *
     * @return array<string, string>
     */
    private function resolveParams(ReflectionClass $ref): array
    {
        $params = [];

        foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
            if ($param->isOptional()) {
                continue;
            }

            $inject = $param->getAttributes(Inject::class);
            $class = $inject !== [] ? $inject[0]->newInstance()->name : $this->resolvableClass($param->getType());

            if ($class !== null) {
                $params[$param->getName()] = $class;
            }
        }

        return $params;
    }

    /**
     * Optional constructor params as name => the entry ids that may fill it. Only the built container knows which
     * of them it provides, so the choice between the entry and the default is left to it. An intersection keeps its
     * default, as it does when the container autowires.
     *
     * @param ReflectionClass<object> $ref
     *
     * @return array<string, non-empty-list<string>>
     */
    private function resolveOptionalParams(ReflectionClass $ref): array
    {
        $params = [];

        foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
            if (!$param->isOptional() || $param->isVariadic()) {
                continue;
            }

            $inject = $param->getAttributes(Inject::class);
            $type = $param->getType();
            $ids = $inject !== [] ? [$inject[0]->newInstance()->name] : [];

            if ($inject === []) {
                foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
                    if ($member instanceof ReflectionNamedType && !$member->isBuiltin() && $member->getName() !== $ref->getName()) {
                        $ids[] = $member->getName();
                    }
                }
            }

            if ($ids !== []) {
                $params[$param->getName()] = $ids;
            }
        }

        return $params;
    }

    /**
     * The container-resolvable class for a parameter type, or null when it has
     * none (builtin, union, untyped). An intersection resolves via its first
     * member, since a single service is bound to every member.
     *
     * @param ?ReflectionType $type
     *
     * @return class-string|null
     */
    private function resolvableClass(null|ReflectionType $type): null|string
    {
        if ($type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && !$member->isBuiltin()) {
                    /**
                     * @var class-string $name
                     */
                    $name = $member->getName();

                    return $name;
                }
            }

            return null;
        }

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            /**
             * @var class-string $name
             */
            $name = $type->getName();

            return $name;
        }

        return null;
    }

    /**
     * Parse @param descriptions from a constructor's docblock.
     *
     * @param ReflectionClass<object> $ref
     *
     * @return array<string, string> Parameter name => description
     */
    private function parseParamDescriptions(ReflectionClass $ref): array
    {
        $constructor = $ref->getConstructor();

        if ($constructor === null) {
            return [];
        }

        $doc = $constructor->getDocComment();

        if ($doc === false) {
            return [];
        }

        $descriptions = [];
        $current = null;

        $lines = preg_split('/\R/', $doc);

        foreach ($lines === false ? [] : $lines as $line) {
            $clean = trim($line, " \t/*");

            if (preg_match('/^@param\s+(.*?)\s*\$(\w+)\s*(.*)$/', $clean, $match) === 1) {
                $current = $match[2];
                $descriptions[$current] = trim($match[3]);

                continue;
            }

            if ($clean === '' || str_starts_with($clean, '@')) {
                $current = null;

                continue;
            }

            if ($current !== null) {
                $descriptions[$current] .= ($descriptions[$current] === '' ? '' : ' ') . $clean;
            }
        }

        return array_filter($descriptions, static fn(string $text): bool => $text !== '');
    }

    /**
     * Extract package metadata from its composer.json.
     *
     * @param array<string, mixed> $meta
     * @param string $name
     *
     * @return PackageMeta
     */
    private function extractMeta(string $name, array $meta, string $path): PackageMeta
    {
        $description = is_string($meta['description'] ?? null) ? $meta['description'] : '';

        $url = '';
        $support = $meta['support'] ?? [];
        if (is_array($support) && is_string($support['source'] ?? null)) {
            $url = $support['source'];
        } elseif (is_string($meta['homepage'] ?? null)) {
            $url = $meta['homepage'];
        }

        $author = '';
        $authors = $meta['authors'] ?? [];
        if (is_array($authors) && isset($authors[0]) && is_array($authors[0])) {
            $authorName = is_string($authors[0]['name'] ?? null) ? $authors[0]['name'] : '';
            $authorEmail = is_string($authors[0]['email'] ?? null) ? $authors[0]['email'] : '';
            $author = $authorEmail !== '' ? "{$authorName} <{$authorEmail}>" : $authorName;
        }

        $requires = is_array($meta['require'] ?? null)
            ? array_values(array_filter(array_keys($meta['require']), static fn(int|string $required): bool => is_string($required) && str_contains($required, '/')))
            : [];

        return new PackageMeta(
            name: $name,
            description: $description,
            url: $url,
            author: $author,
            path: $path,
            requires: $requires,
        );
    }

    /**
     * Recursively list the PHP files under a directory.
     *
     * @param string $directory
     *
     * @return list<string>
     */
    private function findPhpFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Resolve class name.
     *
     * @param string $file
     * @param string $baseDir
     * @param string $namespace
     *
     * @return ?string
     */
    private function resolveClassName(string $file, string $baseDir, string $namespace): null|string
    {
        $relative = str_replace($baseDir . DIRECTORY_SEPARATOR, '', $file);
        $relative = str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
        $relative = preg_replace('/\.php$/', '', $relative);

        if (!is_string($relative)) {
            return null;
        }

        return $namespace . $relative;
    }
}
