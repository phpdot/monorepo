<?php

declare(strict_types=1);

/**
 * Scope helper functions: singleton(), scoped(), transient() definitions and the vendor() path resolver.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container;

use Closure;
use Composer\Autoload\ClassLoader;
use PHPdot\Container\Definition\ScopedDefinition;
use PHPdot\Container\Exception\ContainerException;
use Psr\Container\ContainerInterface;

/**
 * Mark a definition as Singleton (cached forever).
 *
 * @param class-string|Closure|null $implementation
 */
function singleton(string|Closure|null $implementation = null): ScopedDefinition
{
    if ($implementation instanceof Closure) {
        return new ScopedDefinition(Scope::SINGLETON, factory: $implementation);
    }

    return new ScopedDefinition(Scope::SINGLETON, implementation: $implementation);
}

/**
 * Mark a definition as Scoped (cached per context/request).
 *
 * The onDestroy callback fires when the context ends — coroutine end in
 * Swoole, reset() in FPM/CLI — receiving the cached instance and container.
 *
 * @param class-string|Closure|null $implementation
 * @param Closure(object, ContainerInterface): void|null $onDestroy Fires at context end.
 * @param bool $inherit Whether a child execution unit reads the instance its nearest living ancestor holds.
 */
function scoped(
    string|Closure|null $implementation = null,
    Closure|null $onDestroy = null,
    bool $inherit = false,
): ScopedDefinition {
    if ($implementation instanceof Closure) {
        return new ScopedDefinition(Scope::SCOPED, factory: $implementation, onDestroy: $onDestroy, inherit: $inherit);
    }

    return new ScopedDefinition(
        Scope::SCOPED,
        implementation: $implementation,
        onDestroy: $onDestroy,
        inherit: $inherit,
    );
}

/**
 * Mark a definition as Transient (always new).
 *
 * @param class-string|Closure|null $implementation
 */
function transient(string|Closure|null $implementation = null): ScopedDefinition
{
    if ($implementation instanceof Closure) {
        return new ScopedDefinition(Scope::TRANSIENT, factory: $implementation);
    }

    return new ScopedDefinition(Scope::TRANSIENT, implementation: $implementation);
}

/**
 * The optional constructor arguments the container provides, by parameter name; the others are left out, so their
 * defaults apply. An entry that is bound but fails to build throws. Spread it: new Mailer(...optional($c, [...])).
 *
 * @param ContainerInterface $container
 * @param array<string, string|list<string>> $parameters Parameter name => entry id, or the ids of a union in order
 *
 * @return array<string, mixed>
 */
function optional(ContainerInterface $container, array $parameters): array
{
    $ours = $container instanceof ScopedContainer || $container instanceof ContextualContainer ? $container : null;
    $arguments = [];

    foreach ($parameters as $name => $ids) {
        $id = array_find((array) $ids, static fn(string $id): bool => $ours?->provides($id) ?? $container->has($id));

        if ($id !== null) {
            $arguments[$name] = $container->get($id);
        }
    }

    return $arguments;
}

/**
 * Resolve the absolute path to the Composer vendor directory, optionally
 * joined with a relative segment.
 *
 * Uses Composer's documented runtime API — no path arithmetic, no environment
 * guessing. Pass nothing for the vendor dir itself; pass a relative path to
 * get the joined absolute path.
 *
 * @throws ContainerException If no Composer autoloader is registered.
 */
function vendor(string $relative = ''): string
{
    $loaders = ClassLoader::getRegisteredLoaders();

    if ($loaders === []) {
        throw new ContainerException('No Composer autoloader registered.');
    }

    $vendorDir = array_key_first($loaders);

    return $relative === ''
        ? $vendorDir
        : $vendorDir . '/' . ltrim($relative, '/');
}
