<?php

declare(strict_types=1);

/**
 * PHP-DI's container, telling the scope check how an entry is built and whether the object is kept.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Definition;

use Closure;
use DI\Container;
use DI\Definition\DecoratorDefinition;
use DI\Definition\Definition;
use DI\Definition\Exception\InvalidDefinition;
use DI\Definition\FactoryDefinition;
use DI\Definition\Source\MutableDefinitionSource;
use DI\Proxy\ProxyFactoryInterface;
use PHPdot\Container\ScopedContainer;
use Psr\Container\ContainerInterface;

final class ReadableContainer extends Container
{
    private readonly MutableDefinitionSource|null $source;

    private readonly ScopedContainer|null $scoped;

    /**
     * @param array<string, mixed>|MutableDefinitionSource $definitions
     * @param ProxyFactoryInterface|null $proxyFactory
     * @param ContainerInterface|null $wrapperContainer
     */
    public function __construct(
        array|MutableDefinitionSource $definitions = [],
        ProxyFactoryInterface|null $proxyFactory = null,
        ContainerInterface|null $wrapperContainer = null,
    ) {
        $this->scoped = $wrapperContainer instanceof ScopedContainer ? $wrapperContainer : null;

        parent::__construct(
            $definitions,
            $this->scoped === null || $proxyFactory === null ? $proxyFactory : new OwnedProxyFactory($proxyFactory, $this->scoped),
            $wrapperContainer,
        );

        $this->source = $definitions instanceof MutableDefinitionSource ? $definitions : null;
    }

    /**
     * An entry, kept for the life of the process once it is built.
     *
     * @param string $id
     *
     * @return mixed
     */
    public function get(string $id): mixed
    {
        if ($this->scoped === null || array_key_exists($id, $this->resolvedEntries)) {
            return parent::get($id);
        }

        return $this->scoped->keeping($id, fn(): mixed => parent::get($id));
    }

    /**
     * A new object nobody keeps.
     *
     * @param string $name
     * @param array<mixed> $parameters
     *
     * @return mixed
     */
    public function make(string $name, array $parameters = []): mixed
    {
        $make = fn(): mixed => parent::make($name, $parameters);

        return $this->scoped === null ? $make() : $this->scoped->making($make);
    }

    /**
     * Whether an entry is still built by this factory, decorated or not, and not by a definition that replaced it.
     *
     * @param string $id
     * @param Closure $factory
     *
     * @return bool
     */
    public function calls(string $id, Closure $factory): bool
    {
        try {
            $definition = $this->definition($id);
        } catch (InvalidDefinition) {
            return false;
        }

        while ($definition instanceof DecoratorDefinition) {
            $definition = $definition->getDecoratedDefinition();
        }

        return $definition instanceof FactoryDefinition && $definition->getCallable() === $factory;
    }

    /**
     * How an entry is built, or null when PHP-DI has no definition for it.
     *
     * @param string $id
     *
     * @return Definition|null
     */
    public function definition(string $id): Definition|null
    {
        return $this->source?->getDefinition($id);
    }
}
