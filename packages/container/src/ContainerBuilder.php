<?php

declare(strict_types=1);

/**
 * Container Builder
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container;

use Closure;
use DI\Container;
use DI\ContainerBuilder as PHPDIBuilder;
use DI\Definition\ExtendsPreviousDefinition;
use DI\Definition\Helper\FactoryDefinitionHelper;
use DI\FactoryInterface;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Container\Definition\AutowiringBuilder;
use PHPdot\Container\Definition\DefinitionCompiler;
use PHPdot\Container\Definition\ReadableContainer;
use PHPdot\Container\Definition\ScopedDefinition;
use PHPdot\Container\Exception\ContainerException;
use PHPdot\Container\Scanner\AttributeScanner;
use PHPdot\Container\Validation\ScopeValidator;
use PHPdot\Contracts\Container\ContextProviderInterface;
use Psr\Container\ContainerInterface;
use ReflectionClass;

final class ContainerBuilder
{
    private ContextProviderInterface|null $contextProvider = null;
    private bool $scopeValidation = true;

    /**
     * @var list<array<string, mixed>> Accumulated definition batches
     */
    private array $definitionBatches = [];

    /**
     * @var array<string, Scope> Scope map for validation
     */
    private array $scopeMap = [];

    /**
     * @var list<Closure(PHPDIBuilder<Container>): void>
     */
    private array $phpdiConfigurators = [];

    /**
     * @var array<string, array<string, string|Closure>>
     */
    private array $contextualBindings = [];

    private string|null $compilationDir = null;
    private string|null $proxyDir = null;

    /**
     * Set the context provider. Required for Scoped to work beyond FPM.
     *
     * @param ContextProviderInterface $provider
     *
     * @return self
     */
    public function withContextProvider(ContextProviderInterface $provider): self
    {
        $this->contextProvider = $provider;

        return $this;
    }

    /**
     * Enable or disable scope validation, at build and while a singleton's factory runs. Without it a singleton may
     * keep the first request's objects.
     *
     * @param bool $enabled
     *
     * @return ContainerBuilder
     */
    public function withScopeValidation(bool $enabled): self
    {
        $this->scopeValidation = $enabled;

        return $this;
    }

    /**
     * Start a fluent definition that auto-registers when a scope method is called.
     *
     * @param class-string $id The service identifier (class or interface name)
     * @param class-string|Closure|null $implementation Concrete class or factory
     *
     * @return RegisteringDefinitionBuilder
     */
    public function add(string $id, string|Closure|null $implementation = null): RegisteringDefinitionBuilder
    {
        $factory = null;
        $impl = null;

        if ($implementation instanceof Closure) {
            $factory = $implementation;
        } else {
            $impl = $implementation;
        }

        return new RegisteringDefinitionBuilder($this, $id, $impl, $factory);
    }

    /**
     * Start a contextual binding for the given consumer class.
     *
     * @param class-string $consumer
     *
     * @return ContextualBindingBuilder
     */
    public function when(string $consumer): ContextualBindingBuilder
    {
        return new ContextualBindingBuilder($this, $consumer);
    }

    /**
     * Record a consumer-specific binding from an abstract to a concrete.
     *
     * @param string $consumer
     * @param string $abstract
     * @param string|Closure $concrete
     *
     * @return void
     */
    public function addContextualBinding(string $consumer, string $abstract, string|Closure $concrete): void
    {
        $this->contextualBindings[$consumer][$abstract] = $concrete;
    }

    /**
     * Register a definition from a fluent builder result.
     *
     * @param ScopedDefinition $definition
     * @param string $id
     *
     * @return ContainerBuilder
     */
    public function register(string $id, ScopedDefinition $definition): self
    {
        $this->addDefinitions([$id => $definition]);

        return $this;
    }

    /**
     * Add definitions from an array (definition files). The last definition of an id replaces every earlier one,
     * whatever their lifetimes.
     *
     * @param array<string, mixed> $definitions
     *
     * @return ContainerBuilder
     */
    public function addDefinitions(array $definitions): self
    {
        foreach ($definitions as $id => $definition) {
            if ($definition instanceof ScopedDefinition) {
                $this->scopeMap[$id] = $definition->scope;
            } else {
                unset($this->scopeMap[$id]);
            }
        }

        $this->definitionBatches[] = $definitions;

        return $this;
    }

    /**
     * Load definitions from a PHP file that returns an array.
     *
     * The file must `return [...]` an array of definitions in the same shape
     * as accepted by addDefinitions(). Throws if the file is missing or does
     * not return an array — silent no-ops hide bugs.
     *
     * @param string $path
     *
     * @return ContainerBuilder
     */
    public function addDefinitionsFromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new ContainerException("Definitions file not found: {$path}");
        }

        /**
         * @var mixed $definitions
         */
        $definitions = require $path;

        if (!is_array($definitions)) {
            throw new ContainerException("Definitions file must return an array: {$path}");
        }

        /**
         * @var array<string, mixed> $definitions
         */
        return $this->addDefinitions($definitions);
    }

    /**
     * @param class-string $className
     */
    private function inherits(string $className, Scope $scope): bool
    {
        if ($scope !== Scope::SCOPED) {
            return false;
        }

        $attributes = new ReflectionClass($className)->getAttributes(Scoped::class);

        return $attributes !== [] && $attributes[0]->newInstance()->inherit;
    }

    /**
     * Scan classes in a directory for scope attributes.
     *
     * @param string $directory
     *
     * @return ContainerBuilder
     */
    public function scanAttributesIn(string $directory): self
    {
        $scanner = new AttributeScanner();
        $scoped = $scanner->scanDirectory($directory);

        $defs = [];
        foreach ($scoped as $className => $scope) {
            $defs[$className] = new ScopedDefinition($scope, inherit: $this->inherits($className, $scope));
        }

        if ($defs !== []) {
            $this->addDefinitions($defs);
        }

        return $this;
    }

    /**
     * Enable PHP-DI compilation for production.
     *
     * @param string $directory
     *
     * @return ContainerBuilder
     */
    public function enableCompilation(string $directory): self
    {
        $this->compilationDir = $directory;

        return $this;
    }

    /**
     * Enable PHP-DI proxy generation.
     *
     * @param string $directory
     *
     * @return ContainerBuilder
     */
    public function enableProxies(string $directory): self
    {
        $this->proxyDir = $directory;

        return $this;
    }

    /**
     * Raw PHP-DI builder access for advanced configuration.
     *
     * @param Closure(PHPDIBuilder<Container>): void $configurator
     *
     * @return ContainerBuilder
     */
    public function configurePHPDI(Closure $configurator): self
    {
        $this->phpdiConfigurators[] = $configurator;

        return $this;
    }

    /**
     * Build and return a scoped container.
     *
     * Definitions are split by scope, scope rules are validated, and PHP-DI
     * is built with wrapContainer() so every dependency resolves back
     * through the scoped layer.
     *
     * @return ScopedContainer
     */
    public function build(): ScopedContainer
    {
        $contextProvider = $this->contextProvider ?? new ArrayContextProvider();

        /**
         * @var list<array<string, mixed>> PHP-DI definition batches
         */
        $phpdiDefBatches = [];
        $scopedEntries = [];
        $transientEntries = [];
        /**
         * @var array<string, true>
         */
        $phpdiIds = [];
        /**
         * @var array<string, Closure|null> The factories that call the entry's own constructor; one that was replaced is found out by ReadableContainer::calls()
         */
        $constructed = [];
        /**
         * @var array<string, true>
         */
        $followed = [];
        /**
         * @var array<string, true> Entries that extend a scoped or transient one, until a full definition replaces them
         */
        $orphans = [];
        $compiler = new DefinitionCompiler();

        foreach ($this->definitionBatches as $batch) {
            $phpdiDefs = [];

            foreach ($batch as $id => $definition) {
                if (!$this->extends($id, $definition)) {
                    unset($orphans[$id]);
                } elseif (isset($scopedEntries[$id]) || isset($transientEntries[$id])) {
                    $orphans[$id] = true;
                }

                unset($followed[$id], $scopedEntries[$id], $transientEntries[$id], $phpdiIds[$id]);

                if ($definition instanceof ScopedDefinition && $definition->scope === Scope::SINGLETON && ($definition->factory === null || $definition->constructs)) {
                    $followed[$id] = true;
                }

                if ($definition instanceof ScopedDefinition && $definition->scope === Scope::SCOPED) {
                    $scopedEntries[$id] = $definition;
                } elseif ($definition instanceof ScopedDefinition && $definition->scope === Scope::TRANSIENT) {
                    $transientEntries[$id] = $definition;
                } elseif ($definition instanceof ScopedDefinition) {
                    $phpdiIds[$id] = true;
                    if (isset($this->contextualBindings[$id]) && $definition->factory !== null) {
                        $bindings = $this->contextualBindings[$id];
                        $original = $definition->factory;
                        $wrapped = static function (ContainerInterface $c) use ($original, $bindings): mixed {
                            assert($c instanceof ScopedContainer);

                            return $original(new ContextualContainer($c, $bindings));
                        };
                        $definition = new ScopedDefinition(
                            $definition->scope,
                            $definition->implementation,
                            $wrapped,
                            $definition->onDestroy,
                            constructs: $definition->constructs,
                        );
                    }
                    $constructed[$id] = $definition->constructs ? $definition->factory : null;
                    $phpdiDefs[$id] = $compiler->compileSingleton($id, $definition);
                } else {
                    $phpdiIds[$id] = true;
                    $phpdiDefs[$id] = $definition;
                }
            }

            if ($phpdiDefs !== []) {
                $phpdiDefBatches[] = $phpdiDefs;
            }
        }

        $container = new ScopedContainer($contextProvider, $this->contextualBindings, $this->scopeValidation);

        $phpdiBuilder = new AutowiringBuilder($container);

        foreach ($phpdiDefBatches as $batch) {
            $phpdiBuilder->addDefinitions(array_diff_key($batch, $scopedEntries, $transientEntries));
        }

        $phpdiBuilder->addDefinitions([
            ContextProviderInterface::class => $contextProvider,
            ContextResetter::class => \DI\factory(static function () use ($contextProvider): ContextResetter {
                return new ContextResetter($contextProvider);
            }),
        ]);

        if ($this->compilationDir !== null) {
            $phpdiBuilder->enableCompilation($this->compilationDir);
        }

        if ($this->proxyDir !== null) {
            $phpdiBuilder->writeProxiesToFile(true, $this->proxyDir);
        }

        $phpdiBuilder->takeDeclared();

        foreach ($this->phpdiConfigurators as $configurator) {
            $configurator($phpdiBuilder);
        }

        $scopes = $this->scopeMap;

        foreach ($phpdiBuilder->takeDeclared() as [$id, $definition]) {
            if (!$this->extends($id, $definition)) {
                unset($orphans[$id]);
            } elseif (isset($scopedEntries[$id]) || isset($transientEntries[$id])) {
                $orphans[$id] = true;
            }

            unset($scopedEntries[$id], $transientEntries[$id], $scopes[$id]);
        }

        if ($orphans !== []) {
            throw new ContainerException("Cannot extend '" . array_key_first($orphans) . "': the earlier definition is scoped or transient. Define it again in full.");
        }

        if ($this->scopeValidation && $scopes !== []) {
            new ScopeValidator()->validate($scopes, $followed);
        }

        $phpdi = $phpdiBuilder->build();
        $container->setPhpDi($phpdi, $phpdiBuilder->wildcards());

        $phpdi->set(ContainerInterface::class, $container);
        $phpdi->set(FactoryInterface::class, $container);

        foreach (array_keys($phpdiIds) as $id) {
            $factory = $constructed[$id] ?? null;
            $container->registerPhpDiId($id, $factory !== null && $phpdi instanceof ReadableContainer && $phpdi->calls($id, $factory));
        }

        $container->registerPhpDiId(ContextProviderInterface::class);
        $container->registerPhpDiId(ContextResetter::class);
        $container->registerPhpDiId(ContainerInterface::class);
        $container->registerPhpDiId(FactoryInterface::class);

        foreach ($scopedEntries as $id => $definition) {
            $container->registerScoped(
                $id,
                $definition->factory,
                $definition->implementation,
                $definition->onDestroy,
                $definition->inherit,
                $definition->constructs,
            );
        }

        foreach ($transientEntries as $id => $definition) {
            $container->registerTransient($id, $definition->factory, $definition->implementation, $definition->constructs);
        }

        if ($this->scopeValidation) {
            $container->validate();
        }

        return $container;
    }

    /**
     * Whether a definition is DI\decorate() or DI\add(), which extend the earlier one. PHP-DI cannot see a scoped or
     * transient one.
     */
    private function extends(string $id, mixed $definition): bool
    {
        $built = $definition instanceof FactoryDefinitionHelper ? $definition->getDefinition($id) : $definition;

        return $built instanceof ExtendsPreviousDefinition;
    }
}
