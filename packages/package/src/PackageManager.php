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
use PHPdot\Package\Contract\DefinitionsProvider;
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
     * Load cached package definitions into the builder: the configuration itself, the
     * definitions generated from attributes, each package's di.php, then each package's
     * #[Definitions] providers called with the configuration, the last two in package-name
     * order. A later definition wins, so what the application adds after this call overrides
     * them all.
     *
     * @param ContainerBuilder $builder The container builder
     * @param Configuration $config The application's configuration, bound as itself
     *
     * @throws RuntimeException When a di.php or provider named by the manifest is gone or returns no array
     *
     * @return ContainerBuilder The same builder with definitions added
     */
    public function load(ContainerBuilder $builder, Configuration $config): ContainerBuilder
    {
        $builder->addDefinitions([Configuration::class => $config]);

        $path = $this->definitionsPath();

        if (!is_file($path)) {
            return $builder;
        }

        /**
         * @var array<string, mixed> $definitions
         */
        $definitions = require $path;
        $builder->addDefinitions($definitions);

        foreach ($this->manifestDiFiles() as $package => $relative) {
            $file = $this->vendorPath . '/' . $relative;

            if (!is_file($file)) {
                throw new RuntimeException("Package '{$package}' shipped a di.php at '{$file}' when the manifest was built and it is gone. Rebuild the manifest.");
            }

            $builder->addDefinitions(self::definitionsOf($package, $file));
        }

        foreach ($this->manifestProviders() as $package => $providers) {
            foreach ($providers as $provider) {
                $builder->addDefinitions(self::providedBy($package, $provider, $config));
            }
        }

        return $builder;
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
     * Rebuild.
     *
     * @return RebuildResult
     */
    public function rebuild(): RebuildResult
    {
        $previouslyOwnedConfigs = $this->readPreviouslyOwnedConfigs();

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
     * @param Configuration $config The application's configuration
     *
     * @throws RuntimeException When the class is gone or is no provider
     *
     * @return array<string, mixed>
     */
    private static function providedBy(string $package, string $provider, Configuration $config): array
    {
        if (!class_exists($provider) || !is_subclass_of($provider, DefinitionsProvider::class)) {
            throw new RuntimeException("Package '{$package}' named the definitions provider '{$provider}' when the manifest was built and it is gone or no longer implements " . DefinitionsProvider::class . '. Rebuild the manifest.');
        }

        return $provider::definitions($config);
    }

    /**
     * The #[Definitions] providers the manifest names, by package, in package-name order.
     *
     * @return array<string, list<string>>
     */
    private function manifestProviders(): array
    {
        $path = $this->manifestPath();

        if (!is_file($path)) {
            return [];
        }

        $data = require $path;
        $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [];
        $providers = [];

        foreach ($packages as $name => $info) {
            $classes = is_array($info) && is_array($info['definitions'] ?? null) ? $info['definitions'] : [];
            $named = array_values(array_filter($classes, is_string(...)));

            if (is_string($name) && $named !== []) {
                $providers[$name] = $named;
            }
        }

        ksort($providers);

        return $providers;
    }

    /**
     * The di.php files the manifest names, by package, in package-name order, each relative to
     * the vendor directory.
     *
     * @return array<string, string>
     */
    private function manifestDiFiles(): array
    {
        return $this->manifestEntries('di');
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
