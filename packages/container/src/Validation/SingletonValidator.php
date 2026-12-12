<?php

declare(strict_types=1);

/**
 * Finds the scoped service a singleton would keep.
 *
 * It follows what the container would really inject, by the rule that injects it: through bindings, references,
 * transients and classes nobody registered. A factory is opaque here; the container watches it while it runs.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Validation;

use Closure;
use DI\Definition\ArrayDefinition;
use DI\Definition\DecoratorDefinition;
use DI\Definition\Exception\InvalidDefinition;
use DI\Definition\FactoryDefinition;
use DI\Definition\ObjectDefinition;
use DI\Definition\Reference;
use PHPdot\Container\ContextualContainer;
use PHPdot\Container\Definition\Autowiring;
use PHPdot\Container\Definition\Dependency;
use PHPdot\Container\Definition\ReadableContainer;
use PHPdot\Container\Scope;
use PHPdot\Container\ScopedContainer;
use ReflectionClass;
use ReflectionParameter;

final class SingletonValidator
{
    /**
     * @var array<string, true> Singletons checked on their own
     */
    private array $checked = [];

    /**
     * @var array<string, true> Entries known to hold nothing scoped
     */
    private array $clean = [];

    public function __construct(
        private readonly ScopedContainer $container,
        private readonly ReadableContainer $phpdi,
    ) {}

    /**
     * Refuse every singleton that would keep a scoped service.
     *
     * @param list<string> $singletons
     *
     * @throws ScopeMismatchException
     *
     * @return void
     */
    public function validate(array $singletons): void
    {
        $this->checked = array_fill_keys($singletons, true);

        foreach ($singletons as $id) {
            $seen = [$id => true];
            $path = $this->singleton($id, $seen);

            if ($path !== null) {
                throw ScopeMismatchException::through($id, $path);
            }
        }
    }

    /**
     * The way from an entry to the scoped service its object is or would hold, or null when there is none.
     *
     * @param string $id
     *
     * @return non-empty-list<string>|null
     */
    public function path(string $id): array|null
    {
        if (isset($this->clean[$id])) {
            return null;
        }

        $seen = [];
        $path = $this->follow($id, $seen);

        if ($path === null) {
            $this->clean += $seen;
        }

        return $path;
    }

    /**
     * The same for an object PHP-DI would make of a class nobody registered, with some arguments given by the caller.
     *
     * @param string $class
     * @param array<mixed> $given Arguments by parameter name
     *
     * @return non-empty-list<string>|null
     */
    public function made(string $class, array $given): array|null
    {
        try {
            $definition = $this->phpdi->definition($class);
        } catch (InvalidDefinition) {
            return null;
        }

        $skip = [];

        foreach (class_exists($class) ? new ReflectionClass($class)->getConstructor()?->getParameters() ?? [] : [] as $index => $parameter) {
            if (array_key_exists($parameter->getName(), $given)) {
                $skip[$index] = true;
            }
        }

        $seen = [$class => true];
        $path = null;

        foreach ($definition instanceof ObjectDefinition ? $this->parts($definition, $skip) : [$definition] as $held) {
            $path ??= $this->value($held, $seen);
        }

        return $path === null ? null : [$class, ...$path];
    }

    /**
     * Forget what was found: an entry was registered since.
     *
     * @return void
     */
    public function forget(): void
    {
        $this->clean = [];
    }

    /**
     * @param array<string, true> $seen
     *
     * @return non-empty-list<string>|null
     */
    private function follow(string $id, array &$seen): array|null
    {
        if (isset($seen[$id])) {
            return null;
        }

        $seen[$id] = true;
        $scope = $this->container->scope($id);

        if ($scope === Scope::SCOPED) {
            return [$id];
        }

        if ($scope === Scope::SINGLETON) {
            $path = isset($this->checked[$id]) ? null : $this->singleton($id, $seen);
        } else {
            $class = $this->container->constructs($id);
            $path = $class === null ? null : $this->constructor($id, $class, $seen);
        }

        return $path === null ? null : [$id, ...$path];
    }

    /**
     * @param array<string, true> $seen
     *
     * @return non-empty-list<string>|null
     */
    private function singleton(string $id, array &$seen): array|null
    {
        $class = $this->container->constructs($id);

        if ($class !== null) {
            return $this->constructor($id, $class, $seen);
        }

        try {
            return $this->value($this->phpdi->definition($id), $seen);
        } catch (InvalidDefinition) {
            return null;
        }
    }

    /**
     * @param array<string, true> $seen
     *
     * @return non-empty-list<string>|null
     */
    private function constructor(string $id, string $class, array &$seen): array|null
    {
        if (!class_exists($class)) {
            return null;
        }

        foreach (new ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
            $path = $this->parameter($id, $class, $parameter, $seen);

            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $seen
     *
     * @return non-empty-list<string>|null
     */
    private function parameter(string $id, string $class, ReflectionParameter $parameter, array &$seen): array|null
    {
        $resolver = $this->container->resolverFor($id, $class);
        $target = $parameter->isVariadic() ? null : Dependency::of($parameter, $resolver, $class);

        if ($target !== null && $resolver instanceof ContextualContainer) {
            $target = $resolver->target($target);
        }

        return $target === null || $target instanceof Closure ? null : $this->follow($target, $seen);
    }

    /**
     * What a PHP-DI definition, or a value written inside one, would hold.
     *
     * @param array<string, true> $seen
     *
     * @return non-empty-list<string>|null
     */
    private function value(mixed $value, array &$seen): array|null
    {
        if ($value instanceof Reference) {
            return $this->follow($value->getTargetEntryName(), $seen);
        }

        if ($value instanceof FactoryDefinition && $value->getCallable() === Autowiring::ARGUMENT) {
            ['id' => $id, 'class' => $class, 'parameter' => $name] = $value->getParameters();

            return is_string($id) && is_string($class) && class_exists($class) && is_string($name)
                ? $this->parameter($id, $class, new ReflectionParameter([$class, '__construct'], $name), $seen)
                : null;
        }

        foreach ($this->inside($value) as $held) {
            $path = $this->value($held, $seen);

            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @return iterable<mixed>
     */
    private function inside(mixed $value): iterable
    {
        if (is_array($value)) {
            yield from $value;
        } elseif ($value instanceof ArrayDefinition) {
            yield from $value->getValues();
        } elseif ($value instanceof FactoryDefinition) {
            yield from $value->getParameters();

            if ($value instanceof DecoratorDefinition) {
                yield $value->getDecoratedDefinition();
            }
        } elseif ($value instanceof ObjectDefinition) {
            yield from $this->parts($value);
        }
    }

    /**
     * What PHP-DI would give an object: its constructor's arguments, its properties, its methods' arguments.
     *
     * @param array<int, true> $skip Constructor arguments to leave out, by position
     *
     * @return iterable<mixed>
     */
    private function parts(ObjectDefinition $definition, array $skip = []): iterable
    {
        yield from array_diff_key($definition->getConstructorInjection()?->getParameters() ?? [], $skip);

        foreach ($definition->getPropertyInjections() as $property) {
            yield $property->getValue();
        }

        foreach ($definition->getMethodInjections() as $method) {
            yield from $method->getParameters();
        }
    }
}
