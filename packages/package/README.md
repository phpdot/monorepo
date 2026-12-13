# phpdot/package

Attribute-driven package scanning, definition generation, and config scaffolding for PHPdot.

Scans vendor packages for container attributes (`#[Singleton]`, `#[Scoped]`, `#[Transient]`, `#[Config]`, `#[Binds]`, `#[InstallHook]`), generates a cached container definitions file, scaffolds config files with PHPDoc descriptions and environment overrides, runs attribute-discovered install hooks (so packages need no Composer script of their own), and ships a CLI inspector (`vendor/bin/package`) for full visibility into what's installed and what can be overridden.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
  - [How It Works](#how-it-works)
  - [Directory Convention](#directory-convention)
  - [Configurable Paths](#configurable-paths)
  - [Generated Config Files](#generated-config-files)
  - [Generated Definitions](#generated-definitions)
  - [Generated Manifest](#generated-manifest)
  - [Package Definitions: di.php](#package-definitions-diphp)
  - [Definitions from Configuration](#definitions-from-configuration)
  - [Package Translations](#package-translations)
  - [Overriding Defaults](#overriding-defaults)
  - [Server Listeners](#server-listeners)
  - [Build Stops](#build-stops)
  - [CLI Inspector](#cli-inspector)
  - [PackageManager](#packagemanager)
  - [PackageScanner](#packagescanner)
  - [Attributes Reference](#attributes-reference)
  - [Install Hooks](#install-hooks)
  - [File Generation Rules](#file-generation-rules)
  - [API Reference](#api-reference)
- [Architecture](#architecture)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `composer-runtime-api` | `^2.2` |
| `phpdot/config` | `^0.7` |
| `phpdot/container` | `^0.7` |
| `symfony/console` | `^8.0` |

> **For the next tag (after v0.7.3):** generated definitions call `PHPdot\Container\optional()` and pass `constructs:`,
> which `phpdot/container` v0.7.3 and earlier do not have. Raise `phpdot/container` from `^0.7` to the tag that carries
> them, here and in `composer.json`, in the same release.

## Installation

```bash
composer require phpdot/package
```

Add the Composer script to your project:

```json
{
    "scripts": {
        "post-autoload-dump": [
            "PHPdot\\Package\\Composer\\ComposerScript::postAutoloadDump"
        ]
    }
}
```

Every `composer install/update/require/remove` triggers a scan automatically.

---

## Usage

### How It Works

```
composer require phpdot/i18n
    ↓
PackageScanner reads vendor/composer/installed.json
    → finds packages with phpdot/container in require or require-dev
    → extracts package metadata (description, url, author)
    → reflects attributed classes (#[Singleton], #[Scoped], #[Transient], #[Config], #[Binds], #[InstallHook],
      #[ServerListener])
    → stops the build on wiring left to chance (see Build Stops)
    → parses @param PHPDoc descriptions for #[Config] DTOs
    ↓
DefinitionGenerator      → vendor/phpdot/definitions.php    (cached container definitions)
ManifestGenerator        → vendor/phpdot/manifest.php       (package metadata + ownedConfigs ledger)
ConfigFileGenerator      → config/{name}.php                (once, never overwritten)
    ↓
#[InstallHook] handlers  → run after configs exist          (no per-package Composer script)
```

At boot time:

```php
$manager = new PackageManager(__DIR__);
$manager->load($builder, $config);
// → binds Configuration::class and ConfigurationInterface::class to $config
// → requires vendor/phpdot/definitions.php
// → $builder->addDefinitions($definitions)
// → each package's di.php and #[Definitions] provider, a package after the packages it requires
```

Zero reflection at runtime. One `require`. OPcached.

---

### Directory Convention

```
my-app/
├── config/                   VALUES — developer edits these
│   └── i18n.php              auto-generated from #[Config('i18n')]
│
└── vendor/
    └── phpdot/               auto-generated, never edited
        ├── definitions.php
        └── manifest.php
```

`config/` is for values. `vendor/phpdot/` is for framework internals.

Override default bindings directly in your application bootstrap using `phpdot/container`'s API — `add()`, `addDefinitions()`, or `when()->needs()->provide()`. No scaffolded override files.

---

### Configurable Paths

Override directories via `composer.json`:

```json
{
    "config": {
        "vendor-dir": "vendor"
    },
    "extra": {
        "phpdot": {
            "config-dir": "settings",
            "exclude": ["some/package"]
        }
    }
}
```

`PackageManager` reads `composer.json` from the base path and resolves all directories automatically. Defaults: `vendor-dir` = `vendor`, `config-dir` = `config`. Falls back to defaults if `composer.json` is missing. The `exclude` list skips those packages from scanning.

---

### Generated Config Files

When a package has a `#[Config]` DTO, the scanner generates a config file with PHPDoc descriptions from `@param` tags, default values, and environment override blocks:

```php
<?php

declare(strict_types=1);

/**
 * phpdot/i18n
 * Internationalization with ICU MessageFormat, pluggable loaders, PSR-16 caching.
 *
 * @package     phpdot/i18n
 * @see         https://github.com/phpdot/i18n
 * @see         phpdot/config
 * @generated   phpdot/package
 *
 * This is your file — modify it freely, we won't touch it.
 *
 * Note: `composer remove phpdot/i18n` does NOT delete this file.
 * phpdot/package will list it as orphaned on the next rebuild —
 * delete it manually to clean up.
 */

return [
    /**
     * Default language code
     */
    'default' => 'en',
    /**
     * Supported language codes
     */
    'supported' => ['en'],
    /**
     * Base path to translation files
     */
    'path' => '',
    /**
     * Cache TTL in seconds
     */
    'ttl' => 3600,

    /**
     * Environment overrides
     *
     * Values are merged on top of defaults based on the active environment.
     * Handled automatically by phpdot/config.
     */
    'development' => [
    ],
    'production' => [
    ],
    'staging' => [
    ],
];
```

Descriptions come from `@param` PHPDoc on the config DTO constructor. If no `@param` exists, the parameter name is humanized as fallback.

Nested DTOs (a `#[Config]` constructor parameter typed as another DTO class) are recursively scaffolded as nested arrays with the same convention.

---

### Generated Definitions

The `vendor/phpdot/definitions.php` file contains cached `ScopedDefinition` entries with professional docblock headers per package:

```php
<?php

/**
 * PHPdot Container Definitions
 *
 * @generated   phpdot/package
 * @date        2026-04-28T15:30:00+00:00
 * @see         https://github.com/phpdot/package
 *
 * Regenerated on every composer install/update/require/remove.
 * Do not edit — changes will be overwritten.
 */

declare(strict_types=1);

use PHPdot\Container\Definition\ScopedDefinition;
use PHPdot\Container\Scope;
use Psr\Container\ContainerInterface;

return [

    /**
     * phpdot/i18n
     * Internationalization with ICU MessageFormat, pluggable loaders, PSR-16 caching.
     *
     * @see https://github.com/phpdot/i18n
     */

    \PHPdot\I18n\I18nConfig::class => new ScopedDefinition(
        scope: Scope::SINGLETON,
        factory: static fn (ContainerInterface $c): \PHPdot\I18n\I18nConfig
            => $c->get(\PHPdot\Config\Configuration::class)->dto('i18n', \PHPdot\I18n\I18nConfig::class),
    ),

    // ...
];
```

---

An optional constructor parameter is written as `...\PHPdot\Container\optional($c, ['name' => Type::class])`: the built container gives it what is bound for the type, and only when it has nothing does the default apply. A parameter with `#[Inject('name')]` receives the entry of that name, required or optional, and `constructs: true` tells the container that the factory calls the class's own constructor, so `build()` checks its scopes.

### Generated Manifest

The `vendor/phpdot/manifest.php` file contains hand-formatted package metadata plus an `ownedConfigs` ledger used to detect orphaned config files when packages are removed:

```php
<?php

declare(strict_types=1);

/**
 * PHPdot Package Manifest
 *
 * @generated   phpdot/package
 * @date        2026-04-28T15:30:00+00:00
 * @see         https://github.com/phpdot/package
 *
 * Regenerated on every composer install/update/require/remove.
 * Do not edit — changes will be overwritten.
 */

return [

    'generated_at' => '2026-04-28T15:30:00+00:00',

    'ownedConfigs' => [
        'i18n.php',
    ],

    'packages' => [

        'phpdot/i18n' => [
            'description' => 'Internationalization with ICU MessageFormat...',
            'url' => 'https://github.com/phpdot/i18n',
            'author' => 'Omar Hamdan <omar@phpdot.com>',
            'services' => [
                'PHPdot\\I18n\\I18nConfig' => 'SINGLETON',
                'PHPdot\\I18n\\Translator' => 'SCOPED',
            ],
            'configs' => [
                'PHPdot\\I18n\\I18nConfig' => 'i18n',
            ],
            'bindings' => [
                'PHPdot\\I18n\\Loader\\LoaderInterface' => 'PHPdot\\I18n\\Loader\\PhpArrayLoader',
            ],
        ],

    ],

];
```

`ownedConfigs` records config file names relative to the config directory, so the manifest stays portable across machines and install paths. It is consumed on the next rebuild: any name owned previously but not now is resolved against the current config directory and reported as orphaned. The framework never deletes user-owned files automatically; the developer is shown a warning and decides whether to delete.

---

### Package Definitions: di.php

Attributes describe one class each. What they cannot express — a service built by a closure, from
a config value, or bound under a name — a package ships as a `di.php` at its root, returning an
array of container definitions:

```php
// vendor/acme/cache/di.php
use function PHPdot\Container\singleton;

return [
    'cache.pool' => singleton(static fn(ContainerInterface $c): Pool => new Pool(
        $c->get(Connector::class),
        $c->get(CacheConfig::class)->pool,
    )),
];
```

It is the same format an application's own definition files use. The file is found when the
manifest is rebuilt, never searched for at boot, and `PackageManager::load()` adds definitions
in this order — **a later one wins**:

1. the definitions generated from attributes, for every package;
2. each package's `di.php`, then its `#[Definitions]` provider (below), a package after every package it
   requires, otherwise in package-name order;
3. whatever the application adds to the builder after `load()`.

So a package's `di.php` may rebind one of its own attributed classes, and an application
overrides any package by binding the same id, whatever the two lifetimes.

| Condition | What happens |
|---|---|
| no `di.php` | the package contributes its attribute definitions only |
| it does not return an array keyed by id | `RuntimeException` at rebuild, naming the package and the path |
| it throws when required | `RuntimeException` at rebuild, naming the package, with the cause as `previous` |
| two packages bind the same id | `RuntimeException` at `load()`, naming both (one id has one owner) |
| the application binds the same id | the application wins |
| the package does not list `phpdot/container` in `require` or `require-dev` | never loaded |
| a definition names a class that does not exist | fails when that id is first resolved |
| the file is gone since the rebuild | `RuntimeException` at `load()`: rebuild the manifest |

A package that ships a `di.php` keeps `phpdot/container` in `require-dev` and `suggest`, never
in `require`: without a container the file is never read.

The manifest records each file relative to the vendor directory, with the ids it binds;
`package:list` shows how many in its `di` column and `package:show <name>` lists them.

### Definitions from Configuration

A `di.php` is a fixed array. When the ids themselves come from the application's configuration
— one entry per connection named in `config/database.php` — a package ships ONE provider instead:
a class marked `#[Definitions]` that implements `DefinitionsProviderInterface`, both from
phpdot/contracts, so the package needs phpdot/package in neither `require` nor `suggest`. Its one
static method is given the configuration and the manifest:

```php
use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;

#[Definitions]
final class DatabaseDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        // one definition per name in $config->section('database')['connections']
    }
}
```

The manifest gives a provider what only the build knows: `translationPaths()`, the services that
`implementing()` a type, the classes of every package that carry an attribute (`attributed()`: event finds the
packages' `#[Listener]`s this way), and what `optimize` `cached()` for a discovery (null: scan).

**Discoveries.** A scan a package runs over the project's folders implements contracts' `DiscoveryInterface`
(`name()`, package-prefixed, and `discover()`, which finds plain values). The manifest lists every one
(`PackageManager::discoveries()`, refusing two under one name); `optimize` runs each and writes its result, and the
package's provider reads `cached(name)` inside its definition, scanning when there is no file.

The scan lists the provider in the manifest; `load()` calls it on every boot, so a name added to
the configuration is bound without a rebuild. The application's own definitions still win.

**One id has one owner.** A provider (or `di.php`) that defines an id another package defines —
an attribute binding, a service, a config, another provider's entry — stops `load()` naming both.
The one exception is declared: `#[Definitions(replaces: [Router::class])]` lets a provider replace
ids of a package it requires; that package's provider runs first. A declared id that no required
package defines stops the load too.

| Condition | What happens |
|---|---|
| marked `#[Definitions]` without implementing `DefinitionsProviderInterface` | not listed, never called |
| the class is gone since the rebuild | `RuntimeException` at `load()`, naming the package: rebuild the manifest |
| two packages define one id, undeclared | `RuntimeException` at `load()`, naming both |
| `replaces` names an id no required package defines | `RuntimeException` at `load()` |
| the application binds an id the provider returns | the application wins |

### Package Translations

A package ships the text of its own messages as `translations/<language>/*.php` at its root,
each file returning an array; the file name is the first part of the key:

```php
// vendor/acme/cache/translations/en/cache.php
return ['errors' => ['unreachable' => 'The cache cannot be reached.']];   // cache.errors.unreachable
```

The folder is recorded in the manifest when it is rebuilt, never searched for at boot.
`PackageManager::translationPaths()` (and the manifest's `translationPaths()`) returns the folders,
absolute, in package-name order. phpdot/i18n's provider reads them there and builds its loader with
them ahead of the application's own `paths`, so an application replaces any package message by
defining the same key. This package knows nothing of i18n.

| Condition | What happens |
|---|---|
| no `translations` folder | the package contributes no text |
| the package lacks a language | it is passed over for that language |
| two packages define the same key | the later package name wins |
| the application defines the same key | the application wins |
| the package does not list `phpdot/container` in `require` or `require-dev`, or is excluded | never read |
| the folder is gone since the rebuild | `RuntimeException` from `translationPaths()`: rebuild the manifest |

`package:list` marks such a package in its `Translations` column and `package:show <name>`
prints the folder.

---

### Overriding Defaults

Defaults from `definitions.php` can be overridden in your application bootstrap using the `phpdot/container` builder API. No scaffolded file is needed.

| Scenario | API |
|---|---|
| Replace globally with a single binding | `$builder->add($iface, $impl)->singleton()` |
| Replace globally with multiple bindings at once | `$builder->addDefinitions([$iface => $impl, ...])` |
| Replace only for one specific consumer | `$builder->when($consumer)->needs($iface)->provide($impl)` |

Example:

```php
use PHPdot\Container\ContainerBuilder;
use Psr\Http\Message\ResponseFactoryInterface;

$builder = new ContainerBuilder();

// Default: ResponseFactoryInterface → PHPdot\Http\ResponseFactory
// Override globally:
$builder->add(ResponseFactoryInterface::class, fn ($c) => new MyFactory())
    ->singleton();

// Override only when AdminController asks for it:
$builder->when(AdminController::class)
    ->needs(ResponseFactoryInterface::class)
    ->provide(AdminFactory::class);
```

To discover what's available to override, use the CLI inspector below.

---

### Server Listeners

A package's `#[ServerListener]` classes (phpdot/server) run with nothing named by the application.
The scan reads the event each one's `__invoke` takes, and the definitions bind
`PHPdot\Contracts\Server\ServerListenersInterface` to the routes, event class => listener
classes, sorted by class name. The server's factory subscribes them; the classes themselves load
only after the workers fork. When phpdot/server is not installed, the listeners are left out and
the build goes on.

---

### Build Stops

The build stops, and writes nothing, on wiring that would otherwise be left to chance:

- a `#[Binds]` class without a scope attribute: it names the class; no scope is chosen for it;
- two classes that `#[Binds]` the same id: it names both and their packages; the binding belongs
  to the package that owns it;
- a `#[ServerListener]` that cannot be built (abstract) or whose `__invoke` takes no event class.

---

### CLI Inspector

`phpdot/package` ships a binary at `vendor/bin/package` (Composer's `bin` mechanism — installs automatically). It provides full visibility into installed packages, services, configs, and bindings by reading `vendor/phpdot/manifest.php`.

```bash
vendor/bin/package package:list                  # all installed phpdot packages
vendor/bin/package package:show phpdot/http      # one package's full surface + override hints
vendor/bin/package package:paths                 # resolved paths (root, vendor, config, manifest)
vendor/bin/package package:configs               # every config file, owner, presence
vendor/bin/package package:services              # every service across all packages, scope, owner
vendor/bin/package package:bindings              # every interface → implementation, owner
```

Sample output of `vendor/bin/package package:show phpdot/http`:

```
phpdot/http
Advanced HTTP library for PHP. PSR-7/17 native. Framework-agnostic.
https://github.com/phpdot/http

Services
+-----------------------------+-----------+
| Class                       | Scope     |
+-----------------------------+-----------+
| PHPdot\Http\ResponseFactory | SINGLETON |
| PHPdot\Http\HttpConfig      | SINGLETON |
+-----------------------------+-----------+

Configs
+------------------------+-----------------+
| DTO                    | Config file     |
+------------------------+-----------------+
| PHPdot\Http\HttpConfig | config/http.php |
+------------------------+-----------------+

Bindings
+------------------------------------------------+-----------------------------+
| Interface                                      | Default implementation      |
+------------------------------------------------+-----------------------------+
| Psr\Http\Message\ResponseFactoryInterface      | PHPdot\Http\ResponseFactory |
| Psr\Http\Message\StreamFactoryInterface        | PHPdot\Http\ResponseFactory |
| Psr\Http\Message\UriFactoryInterface           | PHPdot\Http\ResponseFactory |
| ...                                            | ...                         |
+------------------------------------------------+-----------------------------+

How to override
  Globally: $builder->add(ResponseFactoryInterface::class, fn ($c) => new MyImpl())->singleton();
  Scoped to one consumer: $builder->when(MyController::class)->needs(ResponseFactoryInterface::class)->provide(MyImpl::class);
```

Project root resolution uses Composer's `\Composer\InstalledVersions::getRootPackage()['install_path']` — no path arithmetic, no environment guessing.

---

### PackageManager

One class. One constructor argument. Full control.

```php
use PHPdot\Package\PackageManager;

$manager = new PackageManager(__DIR__);

$manager->rebuild();              // scan + generate
$manager->clear();                // delete cached files
$manager->load($builder, $config); // bind $config, load definitions into builder
$manager->manifest();             // read package metadata

$manager->basePath();             // /app
$manager->vendorPath();           // /app/vendor
$manager->configPath();           // /app/config
$manager->definitionsPath();      // /app/vendor/phpdot/definitions.php
$manager->manifestPath();         // /app/vendor/phpdot/manifest.php
```

### Application Boot

```php
$manager   = new PackageManager(__DIR__);
$config    = new Configuration(__DIR__ . '/config', $environment, $environments);
$builder   = $manager->load(new ContainerBuilder(), $config);
$container = $builder->build();
```

### Rebuild Result

```php
$result = $manager->rebuild();
// $result->packageCount       int
// $result->serviceCount       int
// $result->bindingCount       int   (number of #[Binds] declarations baked into definitions.php)
// $result->configCount        int
// $result->generatedConfigs   list<string>
// $result->orphanedConfigs    list<string>   paths previously owned but no longer backed by an installed package
```

### Manifest

```php
$manifest = $manager->manifest();
// $manifest->packageNames()
// $manifest->allServices()
// $manifest->allBindings()
// $manifest->allConfigs()
// $manifest->packages['phpdot/i18n']->description
// $manifest->packages['phpdot/i18n']->url
// $manifest->packages['phpdot/i18n']->author
```

---

### PackageScanner

Scans vendor packages or a specific directory for attributed classes.

```php
use PHPdot\Package\Scanner\PackageScanner;

$scanner = new PackageScanner();

// Scan all vendor packages
$result = $scanner->scan($vendorPath);
// $result->classes     list<ScannedClass>
// $result->packages    array<string, PackageMeta>

// Scan a specific directory (e.g. app src/)
$classes = $scanner->scanDirectory($directory, $namespace, $packageName);
// returns list<ScannedClass>
```

The scanner extracts package metadata from `installed.json`:

| Field | Source |
|-------|--------|
| `name` | `name` |
| `description` | `description` (fallback: `''`) |
| `url` | `support.source` or `homepage` (fallback: `''`) |
| `author` | `authors[0].name` + `authors[0].email` as `Name <email>` (fallback: `''`) |

For `#[Config]` classes, the scanner parses `@param` PHPDoc descriptions from the constructor docblock and stores them in `ScannedClass::$paramDescriptions`.

---

### Attributes Reference

| Attribute | Target | Effect |
|-----------|--------|--------|
| `#[Singleton]` | class | Registered as singleton in container |
| `#[Scoped]` | class | Fresh instance per request/coroutine |
| `#[Transient]` | class | New instance every resolution |
| `#[Config('name')]` | class | Singleton, hydrated from `config/{name}.php` via `Configuration::dto()` |
| `#[Binds(Interface::class)]` | class | Registers as default for interface (repeatable). Bakes into `definitions.php` — no separate scaffold file. Needs a scope attribute; one id has one `#[Binds]` across all packages. |
| `#[InstallHook]` | class | Discovered and run once at install (after configs are generated). The class must implement `InstallHandler`. Not a container service. |
| `#[Definitions]` (phpdot/contracts) | class | Called by `load()` with the configuration and the manifest; returns definitions by id. The class must implement `DefinitionsProviderInterface`. `replaces` lists ids of a required package it replaces. Not a container service. |

---

### Install Hooks

A package can run setup logic at install time — filling a generated config, creating a directory, etc. — **without** the app wiring a Composer script per package. Mark a class `#[InstallHook]` and implement `InstallHandler`:

```php
use PHPdot\Package\Attribute\InstallHook;
use PHPdot\Package\Contract\InstallHandler;

#[InstallHook]
final class Installer implements InstallHandler
{
    // CLI-only, runs at composer time (no container) after config files exist.
    public static function install(string $projectRoot, string $configDir): ?string
    {
        // ... return an optional one-line message to log, or null
    }
}
```

The scanner discovers it like any other attribute; `post-autoload-dump` invokes each handler after generating configs, in discovery order, and prints any returned message. The handler is idempotent by contract (it re-runs on every Composer operation). It is **not** registered as a container service.

---

### File Generation Rules

| File | Location | Regenerated | Overwritten |
|------|----------|-------------|-------------|
| Definitions | `vendor/phpdot/definitions.php` | Every Composer operation | Always |
| Manifest | `vendor/phpdot/manifest.php` | Every Composer operation | Always |
| Config | `config/{name}.php` | Once (first install) | Never |

Config files are owned by the developer. They are generated once and never overwritten, even if the package is updated. Removing the package from composer is reported on the next rebuild as an orphan; the developer decides whether to delete the file.

---

### API Reference

### PackageManager

```
__construct(string $basePath, array $environments = ['development', 'production', 'staging'])
load(ContainerBuilder $builder, Configuration $config): ContainerBuilder
rebuild(): RebuildResult
clear(): void
manifest(): ?Manifest
basePath(): string
vendorPath(): string
configPath(): string
definitionsPath(): string
manifestPath(): string
```

### PackageScanner

```
scan(string $vendorPath, list<string> $exclude = []): ScanResult
scanDirectory(string $directory, string $namespace, string $package): list<ScannedClass>
```

### ScanResult

```
list<ScannedClass> $classes
array<string, PackageMeta> $packages
array<string, string> $diFiles      package name => absolute path of its di.php, sorted by name
```

### ScannedClass

```
string $class
Scope $scope
list<class-string> $params
list<class-string> $binds
?string $configName
string $package
array<string, string> $paramDescriptions
bool $installHook
bool $inherit
bool $definitions
```

### PackageMeta

```
string $name
string $description
string $url
string $author
string $path                        absolute package root; '' when unresolved
```

### Manifest

```
array<string, PackageInfo> $packages
string $generatedAt
packageNames(): list<string>
allServices(): array<string, string>
allBindings(): array<string, string>
allConfigs(): array<string, string>
```

### PackageInfo

```
string $name
string $description
string $url
string $author
array<string, string> $services
array<string, string> $configs
array<string, string> $bindings
?list<string> $definitions          ids bound by the package's di.php; null when it ships none
```

### RebuildResult

```
int $packageCount
int $serviceCount
int $bindingCount
int $configCount
list<string> $generatedConfigs
list<string> $orphanedConfigs
```

### ConfigFileGenerator

```
generate(array $classes, array $packages, string $configPath, array $environments = [...]): list<string>
ownedPaths(array $classes, string $configPath): list<string>
```

### DefinitionGenerator

```
generate(array $classes, array $packages = []): string
```

### ManifestGenerator

```
generate(array $classes, array $packages = [], list<string> $ownedConfigs = []): string
```

---

## Architecture

```mermaid
graph TD
    SRC["Installed packages' src<br/><br/>classes with #[Config], #[Binds],<br/>#[Singleton], #[Scoped], #[InstallHook]"]
    SCAN["PackageScanner<br/><br/>reflects attributes into a ScanResult<br/>(ScannedClass + PackageMeta)"]

    subgraph Generators
        direction TB
        CFG["ConfigFileGenerator<br/><br/>writes config/*.php stubs"]
        DEF["DefinitionGenerator<br/><br/>writes container definitions"]
        MAN["ManifestGenerator<br/><br/>writes the Manifest"]
    end

    MGR["PackageManager<br/><br/>loads definitions + Manifest at boot"]
    CLI["Cli/Application<br/><br/>inspector: list / config / services /<br/>bindings / paths"]

    SRC --> SCAN --> Generators --> MGR
    SCAN --> CLI
```

## Testing

The package is standalone-testable:

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # All three
```

## License

MIT.

**This repository is a read-only mirror**, generated by CI from
[phpdot/monorepo](https://github.com/phpdot/monorepo). [Pull requests](https://github.com/phpdot/monorepo/pulls)
and [issues](https://github.com/phpdot/monorepo/issues) belong in the monorepo.
