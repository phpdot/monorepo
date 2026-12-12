<?php

declare(strict_types=1);

/**
 * Scoped Container
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container;

use Closure;
use DI\Container;
use DI\FactoryInterface;
use PHPdot\Container\Attribute\Inject;
use PHPdot\Container\Context\Building;
use PHPdot\Container\Definition\Dependency;
use PHPdot\Container\Definition\ReadableContainer;
use PHPdot\Container\Exception\ContainerException;
use PHPdot\Container\Exception\NotFoundException;
use PHPdot\Container\Validation\ScopeMismatchException;
use PHPdot\Container\Validation\SingletonValidator;
use PHPdot\Contracts\Container\ContextAncestryInterface;
use PHPdot\Contracts\Container\ContextDestroyInterface;
use PHPdot\Contracts\Container\ContextProviderInterface;
use PHPdot\Contracts\Container\ResolutionLockInterface;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

final class ScopedContainer implements ContainerInterface, FactoryInterface
{
    /**
     * How many times an entry's factory may be inside itself.
     */
    private const int FACTORY_DEPTH = 50;

    /**
     * @var array<string, true>
     */
    private array $scopedIds = [];

    /**
     * @var array<string, true>
     */
    private array $transientIds = [];

    /**
     * @var array<string, true>
     */
    private array $phpdiIds = [];

    /**
     * @var array<string, true>
     */
    private array $phpdiKnownIds = [];

    /**
     * @var array<string, Closure|null>
     */
    private array $factories = [];

    /**
     * @var array<string, string|null>
     */
    private array $implementations = [];

    /**
     * @var array<string, Closure(object, ContainerInterface): void>
     */
    private array $onDestroyCallbacks = [];

    /**
     * @var array<string, true> Scoped entries a child execution unit reads from its nearest living ancestor.
     */
    private array $inheritedIds = [];

    /**
     * @var array<string, true> PHP-DI entries already built, which no longer need the lock.
     */
    private array $built = [];

    /**
     * @var array<string, true> Unregistered classes found to be autowirable.
     */
    private array $autowirable = [];

    /**
     * @var array<string, true> Entries whose factory calls their own constructor.
     */
    private array $constructed = [];

    /**
     * @var list<string> The patterns of PHP-DI's wildcard ids.
     */
    private array $wildcards = [];

    private SingletonValidator|null $singletons = null;

    /**
     * How many singletons are being built in the whole process; at none, nothing is refused.
     */
    private int $owners = 0;

    /**
     * What is being built where no context exists, as at boot.
     */
    private Building|null $outside = null;

    private Container $phpdi;

    private readonly ResolutionLockInterface|null $lock;

    private readonly ContextAncestryInterface|null $ancestry;

    /**
     * Create the scoping layer over a context provider and optional
     * contextual bindings.
     *
     * @param ContextProviderInterface $contextProvider
     * @param array<string, array<string, string|Closure>> $contextualBindings
     * @param bool $scopeValidation Whether a singleton is refused a scoped service
     */
    public function __construct(
        private readonly ContextProviderInterface $contextProvider,
        private readonly array $contextualBindings = [],
        private readonly bool $scopeValidation = true,
    ) {
        $this->lock = $contextProvider instanceof ResolutionLockInterface ? $contextProvider : null;
        $this->ancestry = $contextProvider instanceof ContextAncestryInterface ? $contextProvider : null;
    }

    /**
     * Set the underlying PHP-DI container. Called by ContainerBuilder after build.
     *
     * @param Container $phpdi
     * @param list<string> $wildcards The ids PHP-DI matches by pattern
     *
     * @return void
     */
    public function setPhpDi(Container $phpdi, array $wildcards = []): void
    {
        $this->phpdi = $phpdi;
        $this->wildcards = array_map(
            static fn(string $id): string => '#^' . str_replace('\\*', '([^\\\\]+)', preg_quote($id, '#')) . '#',
            $wildcards,
        );
        $this->singletons = $this->scopeValidation && $phpdi instanceof ReadableContainer ? new SingletonValidator($this, $phpdi) : null;
        $this->phpdiKnownIds = array_fill_keys($phpdi->getKnownEntryNames(), true);
    }

    /**
     * Register a scoped entry.
     *
     * The onDestroy callback fires at coroutine end in Swoole or reset() in
     * FPM/CLI, when the active context implements ContextDestroyInterface.
     *
     * @param class-string|null $implementation
     * @param Closure(object, ContainerInterface): void|null $onDestroy Fires when the context ends.
     * @param string $id
     * @param Closure|null $factory
     * @param bool $inherit Whether a child execution unit reads the instance its nearest living ancestor holds.
     * @param bool $constructs Whether the factory calls the entry's own constructor
     *
     * @return void
     */
    public function registerScoped(
        string $id,
        Closure|null $factory = null,
        string|null $implementation = null,
        Closure|null $onDestroy = null,
        bool $inherit = false,
        bool $constructs = false,
    ): void {
        $this->registered($id, $constructs);
        $this->scopedIds[$id] = true;
        if ($inherit) {
            $this->inheritedIds[$id] = true;
        }
        $this->factories[$id] = $factory;
        $this->implementations[$id] = $implementation;
        if ($onDestroy !== null) {
            $this->onDestroyCallbacks[$id] = $onDestroy;
        }
    }

    /**
     * Register a transient entry.
     *
     * @param class-string|null $implementation
     * @param string $id
     * @param ?Closure $factory
     * @param bool $constructs Whether the factory calls the entry's own constructor
     *
     * @return void
     */
    public function registerTransient(string $id, Closure|null $factory = null, string|null $implementation = null, bool $constructs = false): void
    {
        $this->registered($id, $constructs);
        $this->transientIds[$id] = true;
        $this->factories[$id] = $factory;
        $this->implementations[$id] = $implementation;
    }

    /**
     * Register an entry managed by PHP-DI (singletons, values, factories).
     *
     * @param string $id
     * @param bool $constructs Whether the factory calls the entry's own constructor
     *
     * @return void
     */
    public function registerPhpDiId(string $id, bool $constructs = false): void
    {
        $this->registered($id, $constructs);
        $this->phpdiIds[$id] = true;
    }

    /**
     * Get a service. Checks scoped/transient first, then PHP-DI.
     *
     * @param string $id
     *
     * @return mixed
     */
    public function get(string $id): mixed
    {
        $scope = $this->scope($id);

        if ($scope === Scope::SINGLETON) {
            return $this->getShared($id);
        }

        $this->refuse($id);

        if ($scope === Scope::TRANSIENT) {
            return $this->resolve($id);
        }

        return $scope === Scope::SCOPED || class_exists($id) ? $this->getScoped($id) : $this->getShared($id);
    }

    /**
     * Check if a service exists.
     *
     * @param string $id
     *
     * @return bool
     */
    public function has(string $id): bool
    {
        return isset($this->scopedIds[$id])
            || isset($this->transientIds[$id])
            || isset($this->phpdiIds[$id])
            || $this->phpdi->has($id);
    }

    /**
     * Whether an optional dependency on this id is injected: it is bound, or it is a class the container can
     * autowire. Stricter than has(), which is true for any class that can be instantiated. PHP's own classes are
     * values: unbound, one is built only for a parameter that requires it.
     *
     * @param string $id
     * @param bool $required
     *
     * @return bool
     */
    public function provides(string $id, bool $required = false): bool
    {
        if ($this->scope($id) !== null) {
            return true;
        }

        if (!$required && class_exists($id) && new ReflectionClass($id)->isInternal()) {
            return false;
        }

        return $this->provided($id, []);
    }

    /**
     * The scope an entry is registered in, or null when nobody registered it. A wildcard registers names and
     * interfaces; a class that exists is itself.
     *
     * @param string $id
     *
     * @return Scope|null
     */
    public function scope(string $id): Scope|null
    {
        return match (true) {
            isset($this->scopedIds[$id]) => Scope::SCOPED,
            isset($this->transientIds[$id]) => Scope::TRANSIENT,
            isset($this->phpdiIds[$id]), isset($this->phpdiKnownIds[$id]) => Scope::SINGLETON,
            $this->wildcards !== [] && !class_exists($id) && array_any($this->wildcards, static fn(string $pattern): bool => preg_match($pattern, $id) === 1) => Scope::SINGLETON,
            default => null,
        };
    }

    /**
     * The class whose constructor the container's own rule fills for an entry, or null when a factory written by hand
     * or a PHP-DI definition decides.
     *
     * @param string $id
     *
     * @return string|null
     */
    public function constructs(string $id): string|null
    {
        if (isset($this->constructed[$id])) {
            return $id;
        }

        return $this->scope($id) === Scope::SINGLETON || ($this->factories[$id] ?? null) !== null
            ? null
            : $this->implementations[$id] ?? $id;
    }

    /**
     * Build an entry PHP-DI keeps. Called by PHP-DI's side.
     *
     * @template T
     *
     * @param string $id
     * @param Closure(): T $build
     *
     * @return T
     */
    public function keeping(string $id, Closure $build): mixed
    {
        return $this->during($id, false, $build);
    }

    /**
     * Build an object nobody keeps, unless a singleton is being built around it. Called by PHP-DI's side.
     *
     * @template T
     *
     * @param Closure(): T $build
     *
     * @return T
     */
    public function making(Closure $build): mixed
    {
        $owner = $this->building()->owner;

        return $this->during($owner, $owner === null, $build);
    }

    /**
     * The same work, done later for whoever keeps what is being built now.
     *
     * @param Closure $build
     *
     * @return Closure
     */
    public function later(Closure $build): Closure
    {
        $building = $this->building();
        [$owner, $made] = [$building->owner, $building->made];

        return fn(mixed ...$arguments): mixed => $this->during($owner, $made, static fn(): mixed => $build(...$arguments));
    }

    /**
     * Refuse every registered singleton that would keep a scoped service.
     *
     * @throws ScopeMismatchException
     *
     * @return void
     */
    public function validate(): void
    {
        $this->singletons?->validate(array_values(array_filter(
            array_map(strval(...), array_keys($this->phpdiIds + $this->phpdiKnownIds)),
            fn(string $id): bool => $this->scope($id) === Scope::SINGLETON,
        )));
    }

    /**
     * What one constructor parameter of an entry receives. PHP-DI calls this while it builds the entry, so the
     * answer follows what is bound at that moment, by the same rule as a scoped entry. PHP-DI keeps what it builds,
     * also when it builds a lazy object late, unless make() asked for it.
     *
     * @param string $id The entry being built
     * @param class-string $class
     * @param string $parameter
     *
     * @return mixed
     */
    public function argument(string $id, string $class, string $parameter): mixed
    {
        $building = $this->building();

        return $this->during(
            $building->owner ?? ($building->made ? null : $id),
            $building->made,
            fn(): mixed => $this->resolveParameter(new ReflectionParameter([$class, '__construct'], $parameter), $this->resolverFor($id, $class), $class),
        );
    }

    /**
     * Create a fresh instance. Respects scoped/transient entries.
     *
     * @param array<mixed> $parameters
     * @param string $name
     *
     * @return mixed
     */
    public function make(string $name, array $parameters = []): mixed
    {
        $this->refuse($name, $parameters);

        if (isset($this->scopedIds[$name])) {
            return $this->getScoped($name);
        }

        if (isset($this->transientIds[$name])) {
            return $this->resolve($name);
        }

        $make = fn(): mixed => $this->phpdi->make($name, $parameters);

        return $this->lock === null ? $make() : $this->lock->exclusive($name, $make);
    }

    /**
     * Call a callable with autowired parameters. An object named by its entry or class comes from this container, in
     * its own scope.
     *
     * @param mixed $callable
     * @param array<mixed> $parameters
     *
     * @return mixed
     */
    public function call(mixed $callable, array $parameters = []): mixed
    {
        if (is_string($callable) && str_contains($callable, '::')) {
            $callable = explode('::', $callable, 2);
        }

        if (!is_callable($callable)) {
            if (is_string($callable) && $this->has($callable)) {
                $callable = $this->get($callable);
            } elseif (is_array($callable) && is_string($callable[0] ?? null) && $this->has($callable[0])) {
                $callable[0] = $this->get($callable[0]);
            }
        }

        /**
         * @var callable $callable
         */
        return $this->phpdi->call($callable, $parameters);
    }

    /**
     * Get the underlying PHP-DI container.
     *
     * @return Container
     */
    public function phpdi(): Container
    {
        return $this->phpdi;
    }

    /**
     * List every registered service ID in this container — Scoped, Transient,
     * Singleton (via PHP-DI), plus anything PHP-DI knows about (PSR-17 bindings,
     * the container itself, etc.). Sorted alphabetically.
     *
     * Use this together with describe() to introspect the live container at
     * runtime: useful for debug pages, CLI tools, and tests.
     *
     * @return list<string>
     */
    public function entries(): array
    {
        $ids = array_merge(
            array_keys($this->scopedIds),
            array_keys($this->transientIds),
            array_keys($this->phpdiIds),
            $this->phpdi->getKnownEntryNames(),
        );

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * Describe a registered entry — its scope and concrete implementation
     * (if explicitly aliased).
     *
     * The `implementation` field is the class the container will instantiate
     * when an alias is set (e.g. `Router::class → RouterRT::class` returns
     * `RouterRT::class`). Null means resolution goes through autowiring or
     * a factory closure — for the full PHP-DI debug string of singletons,
     * use `phpdi()->debugEntry($id)`.
     *
     * @param string $id
     *
     * @return array{id: string, scope: string, implementation: string|null}
     */
    public function describe(string $id): array
    {
        $scope = strtoupper(($this->scope($id) ?? (class_exists($id) ? Scope::SCOPED : Scope::SINGLETON))->value);

        return [
            'id'             => $id,
            'scope'          => $scope,
            'implementation' => $this->implementations[$id] ?? null,
        ];
    }

    /**
     * @param array<string, true> $asking The classes whose constructors led here; one that needs itself is not autowirable
     */
    private function provided(string $id, array $asking): bool
    {
        if ($this->scope($id) !== null || isset($this->autowirable[$id])) {
            return true;
        }

        if (!class_exists($id)) {
            return $this->phpdi->has($id);
        }

        if (isset($asking[$id]) || !$this->isAutowirable($id, $asking + [$id => true])) {
            return false;
        }

        return $this->autowirable[$id] = true;
    }

    /**
     * The last registration of an id replaces the earlier one, whatever its lifetime.
     */
    private function registered(string $id, bool $constructs): void
    {
        $this->singletons?->forget();
        unset(
            $this->constructed[$id],
            $this->scopedIds[$id],
            $this->transientIds[$id],
            $this->phpdiIds[$id],
            $this->inheritedIds[$id],
            $this->factories[$id],
            $this->implementations[$id],
            $this->onDestroyCallbacks[$id],
        );

        if ($constructs) {
            $this->constructed[$id] = true;
        }
    }

    /**
     * Refuse an entry that is scoped, or holds something scoped, to the singleton being built.
     *
     * @param array<mixed>|null $given The arguments make() was given, or null when it was not make()
     *
     * @throws ScopeMismatchException
     */
    private function refuse(string $id, array|null $given = null): void
    {
        if ($this->singletons === null || $this->owners === 0) {
            return;
        }

        $owner = $this->building()->owner;

        if ($owner === null) {
            return;
        }

        $path = $given !== null && $this->scope($id) === null
            ? $this->singletons->made($id, $given)
            : $this->singletons->path($id);

        if ($path !== null) {
            throw ScopeMismatchException::through($owner, $path);
        }
    }

    /**
     * Whether every constructor parameter can be given something.
     *
     * @param class-string $class
     * @param array<string, true> $asking
     */
    private function isAutowirable(string $class, array $asking): bool
    {
        $ref = new ReflectionClass($class);

        if (!$ref->isInstantiable()) {
            return false;
        }

        foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
            if ($param->isOptional()) {
                continue;
            }

            $inject = $param->getAttributes(Inject::class);

            if ($inject !== []) {
                if (!$this->provided($inject[0]->newInstance()->name, $asking)) {
                    return false;
                }

                continue;
            }

            $type = $param->getType();

            if ($type?->allowsNull() === true) {
                continue;
            }

            $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
            $met = array_any($members, fn(ReflectionType|null $member): bool => $member instanceof ReflectionNamedType
                && !$member->isBuiltin()
                && (isset($this->contextualBindings[$class][$member->getName()]) || $this->provided($member->getName(), $asking)));

            if (!$met) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get a PHP-DI entry; its first build holds the lock so a concurrent caller waits instead of entering PHP-DI.
     *
     * PHP-DI tracks the entries being resolved in one process-wide map, so two units inside one entry read as a cycle.
     */
    private function getShared(string $id): mixed
    {
        if (isset($this->built[$id])) {
            return $this->phpdi->get($id);
        }

        $get = fn(): mixed => $this->phpdi->get($id);
        $entry = $this->lock === null ? $get() : $this->lock->exclusive($id, $get);
        $this->built[$id] = true;

        return $entry;
    }

    /**
     * Get a scoped instance — cached within the current context.
     *
     * @param string $id
     *
     * @return object
     */
    private function getScoped(string $id): object
    {
        $ctx = $this->contextProvider->getContext();

        if ($ctx->has($id)) {
            /**
             * @var object
             */
            return $ctx->get($id);
        }

        if ($this->ancestry !== null && isset($this->inheritedIds[$id])) {
            $inherited = $this->ancestry->inherited($id);

            if ($inherited !== null) {
                $ctx->set($id, $inherited);

                return $inherited;
            }
        }

        $instance = $this->resolve($id);
        $ctx->set($id, $instance);

        if (
            isset($this->onDestroyCallbacks[$id])
            && $ctx instanceof ContextDestroyInterface
        ) {
            $onDestroy = $this->onDestroyCallbacks[$id];
            $resolver = $this;
            $ctx->onDestroy(static function () use ($onDestroy, $instance, $resolver): void {
                try {
                    $onDestroy($instance, $resolver);
                } catch (Throwable) {
                }
            });
        }

        return $instance;
    }

    /**
     * Build a scoped or transient entry, refusing one that needs itself: without this the recursion ends the process.
     * A factory may ask for its own entry and stop, so a circle through one is refused when it does not end.
     *
     * @throws ContainerException
     */
    private function resolve(string $id): object
    {
        $building = $this->building();
        $open = array_keys($building->stack, $id, true);

        if ($open !== []) {
            $circle = array_slice($building->stack, end($open));
            $limit = array_any($circle, fn(string $entry): bool => $this->constructs($entry) === null) ? self::FACTORY_DEPTH : 1;

            if (count($open) >= $limit) {
                throw new ContainerException('Circular dependency: ' . implode(' -> ', [...$circle, $id]) . '.');
            }
        }

        $building->stack[] = $id;

        try {
            return $this->build($id);
        } finally {
            array_pop($building->stack);
        }
    }

    private function building(): Building
    {
        try {
            $ctx = $this->contextProvider->getContext();
        } catch (Throwable) {
            return $this->outside ??= new Building();
        }

        $building = $ctx->get(Building::class);

        if (!$building instanceof Building) {
            $building = new Building();
            $ctx->set(Building::class, $building);
        }

        return $building;
    }

    /**
     * Build while the context knows which singleton keeps the object, if any does.
     *
     * @template T
     *
     * @param string|null $owner
     * @param bool $made
     * @param Closure(): T $build
     *
     * @return T
     */
    private function during(string|null $owner, bool $made, Closure $build): mixed
    {
        $building = $this->building();
        [$before, $wasMade] = [$building->owner, $building->made];
        [$building->owner, $building->made] = [$owner, $made];
        $this->owners += $owner === null ? 0 : 1;

        try {
            return $build();
        } finally {
            [$building->owner, $building->made] = [$before, $wasMade];
            $this->owners -= $owner === null ? 0 : 1;
        }
    }

    /**
     * The container an entry is built with: the contextual bindings of its id, then of its
     * class, over this one.
     *
     * @param string $id
     * @param string $class
     *
     * @return self|ContextualContainer
     */
    public function resolverFor(string $id, string $class): self|ContextualContainer
    {
        $bindings = ($this->contextualBindings[$id] ?? []) + ($this->contextualBindings[$class] ?? []);

        return $bindings === [] ? $this : new ContextualContainer($this, $bindings);
    }

    /**
     * Resolve a fresh instance using factory, implementation, or autowiring.
     *
     * @param string $id
     *
     * @return object
     */
    private function build(string $id): object
    {
        $factory = $this->factories[$id] ?? null;

        if ($factory !== null) {
            $instance = $factory($this->resolverFor($id, $id));
        } else {
            $target = $this->implementations[$id] ?? $id;
            $instance = $this->autowire($target, $id);
        }

        if (!is_object($instance)) {
            throw new ContainerException("Resolution for '{$id}' must return an object.");
        }

        return $instance;
    }

    /**
     * Autowire a class without going through PHP-DI's resolution stack.
     *
     * PHP-DI's `make()` keeps a process-global `entriesBeingResolved` map to
     * detect circular dependencies. In a coroutine runtime that map leaks
     * across coroutines: if a dep's factory suspends mid-resolution (e.g.,
     * `Pool::borrow()` waiting on a `Channel`), a second coroutine entering
     * the same `make()` sees the stale flag and throws a false circular-dep.
     *
     * This method autowires by reflection alone, recursing back into
     * `$this->get()` for each typed dep — keeping resolution coroutine-safe
     * because the only state involved is the per-coroutine context cache.
     *
     * @param class-string|string $class Concrete class to instantiate
     * @param string $id Original entry id (for error messages)
     *
     * @return object
     */
    private function autowire(string $class, string $id): object
    {
        if (!class_exists($class)) {
            throw new NotFoundException("Cannot autowire '{$id}': class '{$class}' does not exist.");
        }

        $ref = new ReflectionClass($class);

        if (!$ref->isInstantiable()) {
            throw new ContainerException("Cannot autowire '{$id}': '{$class}' is not instantiable.");
        }

        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            return $ref->newInstance();
        }

        $resolver = $this->resolverFor($id, $class);

        $args = [];
        foreach ($ctor->getParameters() as $param) {
            if ($param->isVariadic()) {
                break;
            }
            $args[] = $this->resolveParameter($param, $resolver, $class);
        }

        return $ref->newInstanceArgs($args);
    }

    /**
     * Resolve a single constructor parameter.
     *
     * What the container has for the parameter is injected, and a failure to build it is thrown: a default is for a
     * type nobody bound, never a cover for a broken service.
     *
     * @param ReflectionParameter $param
     * @param self|ContextualContainer $resolver
     * @param string $class
     *
     * @return mixed
     */
    private function resolveParameter(ReflectionParameter $param, self|ContextualContainer $resolver, string $class): mixed
    {
        $dependency = Dependency::of($param, $resolver, $class);

        if ($dependency !== null) {
            return $resolver->get($dependency);
        }

        if ($param->isDefaultValueAvailable()) {
            return $param->getDefaultValue();
        }

        $type = $param->getType();

        if ($type?->allowsNull() === true) {
            return null;
        }

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            return $resolver->get($type->getName());
        }

        $reason = match (true) {
            $type === null => 'no type hint and no default value',
            $type instanceof ReflectionNamedType => "builtin type '{$type->getName()}' has no default",
            $type instanceof ReflectionUnionType => 'union type with no resolvable member',
            $type instanceof ReflectionIntersectionType => 'intersection types not supported',
            default => 'unsupported type',
        };

        throw new ContainerException("Cannot autowire parameter \${$param->getName()} of {$class}: {$reason}.");
    }
}
