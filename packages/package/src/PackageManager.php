<?php

declare(strict_types=1);

/**
 * Package Manager
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\DiscoveryInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Package\Contract\InstallHandler;
use PHPdot\Package\Generator\ConfigFileGenerator;
use PHPdot\Package\Generator\DefinitionGenerator;
use PHPdot\Package\Generator\ManifestGenerator;
use PHPdot\Package\Scanner\PackageMeta;
use PHPdot\Package\Scanner\PackageScanner;
use PHPdot\Package\Scanner\ScannedClass;
use ReflectionClass;
use RuntimeException;
use Throwable;

final class PackageManager
{
    private const string PHPDOT_DIR = 'phpdot';
    private const string DEFINITIONS_FILE = 'definitions.php';
    private const string MANIFEST_FILE = 'manifest.php';
    private const string CACHE_DIR = 'cache';

    private readonly string $basePath;
    private readonly string $vendorPath;
    private readonly string $configPath;

    /**
     * @var list<string>
     */
    private readonly array $exclude;

    /**
     * Create the package manager, auto-detecting the project root when omitted.
     *
     * @param string|null $basePath Absolute path to the project root. When null,
     *                              auto-detected from the Composer autoloader
     *                              that resolved this class.
     * @param list<string> $environments Environment names for config override blocks
     */
    public function __construct(
        null|string $basePath = null,
        private readonly array $environments = ['development', 'production', 'staging'],
    ) {
        if ($basePath === null) {
            $this->vendorPath = self::detectVendorPath();
            $this->basePath = self::detectProjectRoot();
        } else {
            $this->basePath = $basePath;
            $this->vendorPath = $basePath . '/' . self::resolveVendorDir($basePath);
        }

        [$configDir, $exclude] = self::readPhpdotExtra($this->basePath);

        $this->configPath = $this->basePath . '/' . $configDir;
        $this->exclude = $exclude;
    }

    /**
     * The project root (the directory of the root composer.json), taken from
     * Composer's runtime metadata. Authoritative even when the vendor directory
     * is relocated via a custom `vendor-dir` (e.g. `protected/vendor`) — no path
     * guessing. Used only when an explicit base path is not supplied.
     *
     * @return string
     */
    private static function detectProjectRoot(): string
    {
        $installPath = InstalledVersions::getRootPackage()['install_path'];
        $resolved = realpath($installPath);

        return $resolved !== false ? $resolved : $installPath;
    }

    /**
     * Detect the vendor directory from the Composer autoloader that registered
     * this class. Falls back to the first registered loader when there is only
     * one. With multiple loaders (e.g. global Composer tools), prefer the one
     * whose vendor path is an ancestor of this file.
     *
     * @return string
     */
    private static function detectVendorPath(): string
    {
        if (!class_exists(ClassLoader::class)) {
            throw new RuntimeException(
                'PackageManager could not auto-detect the project root: Composer autoloader is not loaded. '
                . 'Pass an explicit $basePath to the constructor.',
            );
        }

        $loaders = ClassLoader::getRegisteredLoaders();

        if ($loaders === []) {
            throw new RuntimeException(
                'PackageManager could not auto-detect the project root: no Composer autoloader is registered. '
                . 'Pass an explicit $basePath to the constructor.',
            );
        }

        if (count($loaders) === 1) {
            return array_key_first($loaders);
        }

        $selfFile = (string) new ReflectionClass(self::class)->getFileName();

        foreach (array_keys($loaders) as $vendorPath) {
            if (str_starts_with($selfFile, $vendorPath . DIRECTORY_SEPARATOR)) {
                return $vendorPath;
            }
        }

        return array_key_first($loaders);
    }

    /**
     * Resolve vendor dir.
     *
     * @param string $basePath
     *
     * @return string
     */
    private static function resolveVendorDir(string $basePath): string
    {
        $composerPath = $basePath . '/composer.json';

        if (!is_file($composerPath)) {
            return 'vendor';
        }

        /**
         * @var array<string, mixed> $composer
         */
        $composer = json_decode((string) file_get_contents($composerPath), true, 512, JSON_THROW_ON_ERROR);
        $config = is_array($composer['config'] ?? null) ? $composer['config'] : [];

        return is_string($config['vendor-dir'] ?? null) ? $config['vendor-dir'] : 'vendor';
    }

    /**
     * Read the `extra.phpdot` block from a package's composer.json.
     *
     * @param string $basePath
     *
     * @return array{0: string, 1: list<string>} [configDir, exclude]
     */
    private static function readPhpdotExtra(string $basePath): array
    {
        $composerPath = $basePath . '/composer.json';

        if (!is_file($composerPath)) {
            return ['config', []];
        }

        /**
         * @var array<string, mixed> $composer
         */
        $composer = json_decode((string) file_get_contents($composerPath), true, 512, JSON_THROW_ON_ERROR);
        $extra = is_array($composer['extra'] ?? null) ? $composer['extra'] : [];
        $phpdot = is_array($extra['phpdot'] ?? null) ? $extra['phpdot'] : [];

        $configDir = is_string($phpdot['config-dir'] ?? null) ? $phpdot['config-dir'] : 'config';
        $exclude = is_array($phpdot['exclude'] ?? null)
            ? array_values(array_filter($phpdot['exclude'], 'is_string'))
            : [];

        return [$configDir, $exclude];
    }

    /**
     * Load the package definitions into the builder: the configuration itself, the definitions generated from
     * attributes, then each package's di.php and #[Definitions] provider, a package after every package it requires.
     * What the application adds after this call overrides them all.
     *
     * One id has one owner: a di.php or provider that defines an id another package defines stops the load, unless
     * its provider declares the id in `replaces` and the other package is one it requires.
     *
     * @param ContainerBuilder $builder The container builder
     * @param Configuration $config The application's configuration, bound as itself and as its contract
     *
     * @throws RuntimeException When a di.php or provider named by the manifest is gone or returns no array, or when
     *                          two packages define one id
     *
     * @return ContainerBuilder The same builder with definitions added
     */
    public function load(ContainerBuilder $builder, Configuration $config): ContainerBuilder
    {
        $builder->addDefinitions([Configuration::class => $config, ConfigurationInterface::class => $config]);

        $path = $this->definitionsPath();

        if (!is_file($path)) {
            return $builder;
        }

        /**
         * @var array<string, mixed> $definitions
         */
        $definitions = require $path;
        $builder->addDefinitions($definitions);

        $packages = $this->manifestPackages();
        $owners = self::generatedOwners($packages);
        $manifest = new LoadedManifest($this);

        foreach (self::inRequireOrder($packages) as $package) {
            $info = $packages[$package];
            $relative = self::diPathOf($info);

            if ($relative !== null) {
                $file = $this->vendorPath . '/' . $relative;

                if (!is_file($file)) {
                    throw new RuntimeException("Package '{$package}' shipped a di.php at '{$file}' when the manifest was built and it is gone. Rebuild the manifest.");
                }

                $added = self::definitionsOf($package, $file);
                self::claim($owners, $package, $added, [], []);
                $builder->addDefinitions($added);
            }

            foreach (self::providersOf($info) as $provider => $replaces) {
                $added = self::providedBy($package, $provider, $config, $manifest);
                self::claim($owners, $package, $added, $replaces, self::requiresOf($info));
                $builder->addDefinitions($added);
            }
        }

        return $builder;
    }

    /**
     * What `optimize` wrote for one discovery, or null when nothing is cached.
     *
     * @param string $name The discovery's name
     *
     * @throws RuntimeException When the cached file holds no array
     *
     * @return array<mixed>|null
     */
    public function cached(string $name): array|null
    {
        $file = $this->cachePath() . '/' . $name . '.php';

        if (!is_file($file)) {
            return null;
        }

        $value = (static fn(): mixed => require $file)();

        return is_array($value) ? $value : throw new RuntimeException("The cached discovery '{$file}' holds no array. Run optimize again or optimize:clear.");
    }

    /**
     * Write one discovery's result where `cached()` reads it.
     *
     * @param string $name The discovery's name
     * @param array<mixed> $value What the discovery found, as plain values
     *
     * @return void
     */
    public function cache(string $name, array $value): void
    {
        $dir = $this->cachePath();

        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }

        $path = $dir . '/' . $name . '.php';
        $tmp = $path . '.tmp.' . getmypid();
        file_put_contents($tmp, "<?php\n\nreturn " . var_export($value, true) . ";\n");
        rename($tmp, $path);

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }

    /**
     * Remove everything `optimize` wrote, so every discovery scans again.
     *
     * @return void
     */
    public function clearCache(): void
    {
        $files = glob($this->cachePath() . '/*.php');

        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
    }

    /**
     * The folder `optimize` writes into, beside the manifest.
     *
     * @return string
     */
    public function cachePath(): string
    {
        return $this->phpdotDir() . '/' . self::CACHE_DIR;
    }

    /**
     * The manifest as a definitions provider reads it.
     *
     * @return ManifestInterface
     */
    public function loadedManifest(): ManifestInterface
    {
        return new LoadedManifest($this);
    }

    /**
     * The translations folders the installed packages ship, absolute, in package-name order.
     * A translation loader reads them before the application's own folders, so the
     * application's text wins.
     *
     * @throws RuntimeException When a folder named by the manifest is gone
     *
     * @return list<string>
     */
    public function translationPaths(): array
    {
        $paths = [];

        foreach ($this->manifestEntries('translations') as $package => $relative) {
            $folder = realpath($this->vendorPath . '/' . $relative);

            if ($folder === false || !is_dir($folder)) {
                throw new RuntimeException("Package '{$package}' shipped translations at '{$this->vendorPath}/{$relative}' when the manifest was built and they are gone. Rebuild the manifest.");
            }

            $paths[] = $folder;
        }

        return $paths;
    }

    /**
     * Every class of every installed package that carries the attribute, in package-name order.
     *
     * @param class-string $attribute
     *
     * @return list<class-string>
     */
    public function attributed(string $attribute): array
    {
        $path = $this->manifestPath();

        if (!is_file($path)) {
            return [];
        }

        $data = require $path;
        $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [];
        ksort($packages);
        $classes = [];

        foreach ($packages as $info) {
            $marked = is_array($info) && is_array($info['attributed'] ?? null) ? ($info['attributed'][$attribute] ?? []) : [];

            foreach (is_array($marked) ? $marked : [] as $class) {
                if (is_string($class) && class_exists($class)) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }

    /**
     * Every installed package's discoveries, in package-name order: what `optimize` runs.
     *
     * @throws RuntimeException When two discoveries keep their result under one name
     *
     * @return list<DiscoveryInterface>
     */
    public function discoveries(): array
    {
        $path = $this->manifestPath();

        if (!is_file($path)) {
            return [];
        }

        $data = require $path;
        $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [];
        ksort($packages);
        $discoveries = [];

        foreach ($packages as $info) {
            $listed = is_array($info) && is_array($info['discoveries'] ?? null) ? $info['discoveries'] : [];

            foreach ($listed as $class) {
                if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, DiscoveryInterface::class)) {
                    continue;
                }

                $discovery = new $class();
                $name = $discovery->name();

                if (isset($discoveries[$name])) {
                    throw new RuntimeException(sprintf("Two discoveries keep their result under '%s': %s and %s.", $name, $discoveries[$name]::class, $class));
                }

                $discoveries[$name] = $discovery;
            }
        }

        return array_values($discoveries);
    }

    /**
     * Rebuild.
     *
     * @return RebuildResult
     */
    public function rebuild(): RebuildResult
    {
        $previouslyOwnedConfigs = $this->readPreviouslyOwnedConfigs();
        $this->clearCache();

        $scanner = new PackageScanner();
        $scanResult = $scanner->scan($this->vendorPath, $this->exclude);

        $classes = $scanResult->classes;
        $packages = $scanResult->packages;

        $configGenerator = new ConfigFileGenerator();

        $prefix = rtrim($this->configPath, '/') . '/';
        $ownedConfigs = array_map(
            static fn(string $path): string => str_starts_with($path, $prefix)
                ? substr($path, strlen($prefix))
                : basename($path),
            $configGenerator->ownedPaths($classes, $this->configPath),
        );

        $defGenerator = new DefinitionGenerator();
        $defContent = $defGenerator->generate($classes, $packages);
        $this->writePhpdotFile(self::DEFINITIONS_FILE, $defContent);

        $di = [];

        foreach ($scanResult->diFiles as $package => $file) {
            $di[$package] = [
                'path' => $this->relativeToVendor($file),
                'ids' => array_keys(self::definitionsOf($package, $file)),
            ];
        }

        $manifestGenerator = new ManifestGenerator();
        $manifestContent = $manifestGenerator->generate(
            $classes,
            $packages,
            $ownedConfigs,
            $di,
            array_map($this->relativeToVendor(...), $scanResult->translations),
        );
        $this->writePhpdotFile(self::MANIFEST_FILE, $manifestContent);

        $generatedConfigs = $configGenerator->generate(
            $classes,
            $packages,
            $this->configPath,
            $this->environments,
        );

        $serviceCount = 0;
        $bindingCount = 0;
        $configCount = 0;
        $packageNames = [];

        foreach ($classes as $scanned) {
            if ($scanned->scope !== null) {
                $serviceCount++;
            }

            $bindingCount += count($scanned->binds);

            if ($scanned->configName !== null) {
                $configCount++;
            }

            $packageNames[$scanned->package] = true;
        }

        $installMessages = $this->runInstallHooks($classes);

        $orphanedConfigs = [];

        foreach (array_diff($previouslyOwnedConfigs, $ownedConfigs) as $name) {
            $path = $this->configPath . '/' . $name;

            if (is_file($path)) {
                $orphanedConfigs[] = $path;
            }
        }

        return new RebuildResult(
            packageCount: count($packageNames),
            serviceCount: $serviceCount,
            bindingCount: $bindingCount,
            configCount: $configCount,
            generatedConfigs: $generatedConfigs,
            orphanedConfigs: $orphanedConfigs,
            installMessages: $installMessages,
        );
    }

    /**
     * Invoke discovered #[InstallHook] handlers now that config files exist.
     * Handlers are idempotent by contract; this runs CLI-only at composer time.
     *
     * @param list<ScannedClass> $classes
     *
     * @return list<string> One-line messages returned by the handlers
     */
    private function runInstallHooks(array $classes): array
    {
        $messages = [];

        foreach ($classes as $scanned) {
            if (!$scanned->installHook) {
                continue;
            }

            $handler = $scanned->class;

            if (!is_a($handler, InstallHandler::class, true)) {
                continue;
            }

            $message = $handler::install($this->basePath, $this->configPath);

            if ($message !== null) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * Read the `ownedConfigs` list from the previous manifest. Returns an
     * empty list on first run (no manifest yet) or when the manifest
     * predates this ledger format.
     *
     * @return list<string>
     */
    private function readPreviouslyOwnedConfigs(): array
    {
        $path = $this->phpdotDir() . '/' . self::MANIFEST_FILE;

        if (!is_file($path)) {
            return [];
        }

        /**
         * @var mixed $data
         */
        $data = require $path;

        if (!is_array($data)) {
            return [];
        }

        $configs = $data['ownedConfigs'] ?? [];

        return is_array($configs) ? array_values(array_filter($configs, 'is_string')) : [];
    }

    /**
     * Clear.
     *
     * @return void
     */
    public function clear(): void
    {
        $dir = $this->phpdotDir();

        $defPath = $dir . '/' . self::DEFINITIONS_FILE;

        if (is_file($defPath)) {
            unlink($defPath);
        }

        $manifestPath = $dir . '/' . self::MANIFEST_FILE;

        if (is_file($manifestPath)) {
            unlink($manifestPath);
        }
    }

    /**
     * Render the original default config content for a package's #[Config]
     * classes without writing anything to disk, so `package:config` can show
     * the pristine defaults without ever touching the developer's own file.
     *
     * @param string $package The composer package name (e.g. phpdot/database)
     *
     * @return array<string, string> Config file name => generated content
     */
    public function renderConfig(string $package): array
    {
        $scanResult = (new PackageScanner())->scan($this->vendorPath, $this->exclude);
        $generator = new ConfigFileGenerator();

        $rendered = [];

        foreach ($scanResult->classes as $scanned) {
            if ($scanned->package !== $package || $scanned->configName === null) {
                continue;
            }

            $meta = $scanResult->packages[$package] ?? new PackageMeta(name: $package);
            $rendered[$scanned->configName] = $generator->render($scanned, $meta, $this->environments);
        }

        return $rendered;
    }

    /**
     * Manifest.
     *
     * @return ?Manifest
     */
    public function manifest(): null|Manifest
    {
        $path = $this->phpdotDir() . '/' . self::MANIFEST_FILE;

        if (!is_file($path)) {
            return null;
        }

        /**
         * @var array{
         *     generated_at: string,
         *     packages: array<string, array{
         *         description: string,
         *         url: string,
         *         author: string,
         *         services: array<string, string>,
         *         bindings: array<string, string>,
         *         configs: array<string, string>,
         *         di?: array{path: string, ids: list<string>}|null,
         *         translations?: string|null
         *     }>
         *} $data
         */
        $data = require $path;

        $packages = [];

        foreach ($data['packages'] as $name => $info) {
            $packages[$name] = new PackageInfo(
                name: $name,
                description: $info['description'],
                url: $info['url'],
                author: $info['author'],
                services: $info['services'],
                configs: $info['configs'],
                bindings: $info['bindings'],
                definitions: isset($info['di']) ? $info['di']['ids'] : null,
                translations: $info['translations'] ?? null,
            );
        }

        return new Manifest(
            packages: $packages,
            generatedAt: $data['generated_at'],
        );
    }

    /**
     * Base path.
     *
     * @return string
     */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /**
     * Vendor path.
     *
     * @return string
     */
    public function vendorPath(): string
    {
        return $this->vendorPath;
    }

    /**
     * Config path.
     *
     * @return string
     */
    public function configPath(): string
    {
        return $this->configPath;
    }

    /**
     * Definitions path.
     *
     * @return string
     */
    public function definitionsPath(): string
    {
        return $this->phpdotDir() . '/' . self::DEFINITIONS_FILE;
    }

    /**
     * Manifest path.
     *
     * @return string
     */
    public function manifestPath(): string
    {
        return $this->phpdotDir() . '/' . self::MANIFEST_FILE;
    }

    /**
     * Phpdot dir.
     *
     * @return string
     */
    private function phpdotDir(): string
    {
        return $this->vendorPath . '/' . self::PHPDOT_DIR;
    }

    /**
     * What a package's di.php returns.
     *
     * @param string $package
     * @param string $file
     *
     * @throws RuntimeException When the file throws or returns anything but an array keyed by id
     *
     * @return array<string, mixed>
     */
    private static function definitionsOf(string $package, string $file): array
    {
        try {
            $definitions = (static fn(): mixed => require $file)();
        } catch (Throwable $failure) {
            throw new RuntimeException("Package '{$package}': '{$file}' failed: {$failure->getMessage()}", 0, $failure);
        }

        if (!is_array($definitions)) {
            throw new RuntimeException("Package '{$package}': '{$file}' must return an array of container definitions, " . get_debug_type($definitions) . ' returned.');
        }

        $byId = [];

        foreach ($definitions as $id => $definition) {
            if (!is_string($id)) {
                throw new RuntimeException("Package '{$package}': '{$file}' must key every definition by its id; {$id} is not one.");
            }

            $byId[$id] = $definition;
        }

        return $byId;
    }

    /**
     * What a package's #[Definitions] provider returns for this configuration.
     *
     * @param string $package The package that ships the provider, for the error
     * @param string $provider The provider class the manifest names
     * @param ConfigurationInterface $config The application's configuration
     * @param ManifestInterface $manifest What the manifest knows
     *
     * @throws RuntimeException When the class is gone or is no provider
     *
     * @return array<string, mixed>
     */
    private static function providedBy(string $package, string $provider, ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        if (!class_exists($provider) || !is_subclass_of($provider, DefinitionsProviderInterface::class)) {
            throw new RuntimeException("Package '{$package}' named the definitions provider '{$provider}' when the manifest was built and it is gone or no longer implements " . DefinitionsProviderInterface::class . '. Rebuild the manifest.');
        }

        return $provider::definitions($config, $manifest);
    }

    /**
     * Record the package as the owner of every id it adds; an id another package already owns stops the load
     * unless it is declared in `replaces` and that package is one this one requires.
     *
     * @param array<string, string> $owners Id => the package that defines it, updated in place
     * @param string $package The package adding the definitions
     * @param array<string, mixed> $added The definitions it adds
     * @param list<string> $replaces The ids its provider declares it replaces
     * @param list<string> $requires The phpdot packages it requires
     *
     * @throws RuntimeException When two packages define one id, or a declared replace replaces nothing
     *
     * @return void
     */
    private static function claim(array &$owners, string $package, array $added, array $replaces, array $requires): void
    {
        foreach ($replaces as $id) {
            $owner = $owners[$id] ?? null;

            if ($owner === null || $owner === $package || !in_array($owner, $requires, true)) {
                throw new RuntimeException("Package '{$package}' declares it replaces '{$id}', which no package it requires defines.");
            }
        }

        foreach (array_keys($added) as $id) {
            $owner = $owners[$id] ?? null;

            if ($owner !== null && $owner !== $package && !in_array($id, $replaces, true)) {
                throw new RuntimeException("Packages '{$owner}' and '{$package}' both define '{$id}'. One id has one owner: remove one, or let '{$package}' declare it in #[Definitions(replaces: [...])] over a package it requires.");
            }

            $owners[$id] = $package;
        }
    }

    /**
     * The package that owns each id the generated definitions hold: its services, bindings and configs.
     *
     * @param array<string, array<mixed>> $packages The manifest's packages
     *
     * @return array<string, string>
     */
    private static function generatedOwners(array $packages): array
    {
        $owners = [];

        foreach ($packages as $name => $info) {
            foreach (['services', 'bindings', 'configs'] as $key) {
                $entries = is_array($info[$key] ?? null) ? $info[$key] : [];

                foreach (array_keys($entries) as $id) {
                    if (is_string($id)) {
                        $owners[$id] = $name;
                    }
                }
            }
        }

        return $owners;
    }

    /**
     * The packages in name order, each moved after every package it requires.
     *
     * @param array<string, array<mixed>> $packages
     *
     * @return list<string>
     */
    private static function inRequireOrder(array $packages): array
    {
        $names = array_keys($packages);
        sort($names);
        $ordered = [];
        $visiting = [];

        $visit = static function (string $name) use (&$visit, &$ordered, &$visiting, $packages): void {
            if (in_array($name, $ordered, true) || isset($visiting[$name])) {
                return;
            }

            $visiting[$name] = true;

            foreach (self::requiresOf($packages[$name]) as $required) {
                if (isset($packages[$required])) {
                    $visit($required);
                }
            }

            $ordered[] = $name;
        };

        foreach ($names as $name) {
            $visit($name);
        }

        return $ordered;
    }

    /**
     * The phpdot packages a manifest entry says it requires.
     *
     * @param array<mixed> $info
     *
     * @return list<string>
     */
    private static function requiresOf(array $info): array
    {
        $requires = is_array($info['requires'] ?? null) ? $info['requires'] : [];

        return array_values(array_filter($requires, is_string(...)));
    }

    /**
     * A manifest entry's providers, each with the ids it declares it replaces.
     *
     * @param array<mixed> $info
     *
     * @return array<string, list<string>>
     */
    private static function providersOf(array $info): array
    {
        $providers = [];
        $entries = is_array($info['definitions'] ?? null) ? $info['definitions'] : [];

        foreach ($entries as $class => $replaces) {
            if (is_string($class)) {
                $providers[$class] = is_array($replaces) ? array_values(array_filter($replaces, is_string(...))) : [];
            }
        }

        return $providers;
    }

    /**
     * A manifest entry's di.php, relative to the vendor directory, when it ships one.
     *
     * @param array<mixed> $info
     *
     * @return string|null
     */
    private static function diPathOf(array $info): string|null
    {
        $entry = $info['di'] ?? null;
        $relative = is_array($entry) ? ($entry['path'] ?? null) : null;

        return is_string($relative) ? $relative : null;
    }

    /**
     * The manifest's packages, by name.
     *
     * @return array<string, array<mixed>>
     */
    private function manifestPackages(): array
    {
        $path = $this->manifestPath();

        if (!is_file($path)) {
            return [];
        }

        $data = require $path;
        $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [];
        $byName = [];

        foreach ($packages as $name => $info) {
            if (is_string($name) && is_array($info)) {
                $byName[$name] = $info;
            }
        }

        return $byName;
    }

    /**
     * What the manifest records per package under one key (`di` or `translations`), by package,
     * in package-name order, each a path relative to the vendor directory.
     *
     * @param string $key
     *
     * @return array<string, string>
     */
    private function manifestEntries(string $key): array
    {
        $path = $this->manifestPath();

        if (!is_file($path)) {
            return [];
        }

        $data = require $path;
        $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [];
        $files = [];

        foreach ($packages as $name => $info) {
            $entry = is_array($info) ? ($info[$key] ?? null) : null;
            $relative = is_array($entry) ? ($entry['path'] ?? null) : $entry;

            if (is_string($name) && is_string($relative)) {
                $files[$name] = $relative;
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * A path as seen from the vendor directory, so the manifest still holds when the
     * application is built in one place and run in another.
     *
     * @param string $file An absolute path
     *
     * @return string
     */
    private function relativeToVendor(string $file): string
    {
        $vendor = realpath($this->vendorPath);
        $from = explode('/', trim($vendor === false ? $this->vendorPath : $vendor, '/'));
        $to = explode('/', trim($file, '/'));

        while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }

        return str_repeat('../', count($from)) . implode('/', $to);
    }

    /**
     * Write phpdot file.
     *
     * @param string $filename
     * @param string $content
     *
     * @return void
     */
    private function writePhpdotFile(string $filename, string $content): void
    {
        $dir = $this->phpdotDir();

        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }

        $path = $dir . '/' . $filename;
        $tmp = $path . '.tmp.' . getmypid();
        file_put_contents($tmp, $content);
        rename($tmp, $path);

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }
}
