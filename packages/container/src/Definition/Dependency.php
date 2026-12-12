<?php

declare(strict_types=1);

/**
 * Which container entry a constructor parameter receives. The one rule every way of building an object follows.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Definition;

use PHPdot\Container\Attribute\Inject;
use PHPdot\Container\ContextualContainer;
use PHPdot\Container\ScopedContainer;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;

final class Dependency
{
    /**
     * Whether the container could have something for the parameter: it is optional, named, or typed with a class.
     *
     * @param ReflectionParameter $parameter
     *
     * @return bool
     */
    public static function possible(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();
        $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

        return !$parameter->isVariadic() && (
            $parameter->isOptional()
            || $parameter->getAttributes(Inject::class) !== []
            || array_any($members, static fn(ReflectionType|null $member): bool => $member instanceof ReflectionNamedType && !$member->isBuiltin())
        );
    }

    /**
     * The entry to inject, or null when the container has none for the parameter, so its default applies.
     *
     * An #[Inject] name wins over the type; an optional one nobody bound leaves the default. A union receives its
     * first member the container provides. An optional parameter of the class's own type (a parent, a next) is never itself, unless the consumer has a binding for it.
     *
     * @param ReflectionParameter $parameter
     * @param ScopedContainer|ContextualContainer $container
     * @param string $class The class the parameter belongs to
     *
     * @return string|null
     */
    public static function of(ReflectionParameter $parameter, ScopedContainer|ContextualContainer $container, string $class): string|null
    {
        $inject = $parameter->getAttributes(Inject::class);

        if ($inject !== []) {
            $name = $inject[0]->newInstance()->name;

            return $parameter->isOptional() && !$container->provides($name) ? null : $name;
        }

        $type = $parameter->getType();
        $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

        foreach ($members as $member) {
            if (!$member instanceof ReflectionNamedType || $member->isBuiltin()) {
                continue;
            }

            $name = $member->getName();

            if ($parameter->isOptional() && $name === $class && !($container instanceof ContextualContainer && $container->binds($name))) {
                continue;
            }

            if ($container->provides($name, !$parameter->isOptional())) {
                return $name;
            }
        }

        return null;
    }
}
