<?php

declare(strict_types=1);

/**
 * PHP-DI's builder with the container's own autowiring in place of PHP-DI's, for every definition it reads.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Definition;

use DI\Container;
use DI\ContainerBuilder;
use DI\Definition\Source\DefinitionArray;
use DI\Definition\Source\DefinitionFile;
use DI\Definition\Source\DefinitionSource;
use PHPdot\Container\ScopedContainer;

/**
 * @extends ContainerBuilder<Container>
 */
final class AutowiringBuilder extends ContainerBuilder
{
    private readonly Autowiring $autowiring;

    private bool $attributes = false;

    private bool $reflection = true;

    /**
     * @var list<string> The ids with a wildcard in them
     */
    private array $wildcards = [];

    /**
     * @var list<array{string, mixed}>
     */
    private array $declared = [];

    /**
     * @param ScopedContainer $container The container PHP-DI resolves every dependency through
     */
    public function __construct(ScopedContainer $container)
    {
        parent::__construct(ReadableContainer::class);

        $this->autowiring = new Autowiring();
        $this->wrapContainer($container);
        $this->addDefinitions($this->autowiring);
    }

    /**
     * Read PHP-DI's attributes, or stop reading them.
     *
     * @param bool $bool
     *
     * @return self
     */
    public function useAttributes(bool $bool): self
    {
        parent::useAttributes($bool);
        $this->attributes = $bool;
        $this->autowiring->read($this->attributes, $this->reflection);

        return $this;
    }

    /**
     * Turn autowiring on or off.
     *
     * @param bool $bool
     *
     * @return self
     */
    public function useAutowiring(bool $bool): self
    {
        parent::useAutowiring($bool);
        $this->reflection = $bool;
        $this->autowiring->read($this->attributes, $this->reflection);

        return $this;
    }

    /**
     * The ids that stand for many, as `App\*Repository`.
     *
     * @return list<string>
     */
    public function wildcards(): array
    {
        return $this->wildcards;
    }

    /**
     * What was added since the last time this was asked: each id and its definition, in order.
     *
     * @return list<array{string, mixed}>
     */
    public function takeDeclared(): array
    {
        $declared = $this->declared;
        $this->declared = [];

        return $declared;
    }

    /**
     * Add definitions, autowired by the container's own rule.
     *
     * @param string|array<mixed>|DefinitionSource ...$definitions
     *
     * @return self
     */
    public function addDefinitions(string|array|DefinitionSource ...$definitions): self
    {
        foreach ($definitions as $definition) {
            $entries = is_string($definition) && is_file($definition) ? require $definition : $definition;

            if (is_array($entries)) {
                $definition = $entries;
                $ids = array_filter(array_keys($entries), static fn(int|string $id): bool => str_contains((string) $id, '*'));
                $this->wildcards = [...$this->wildcards, ...array_map(strval(...), array_values($ids))];
            }

            foreach ($definition instanceof DefinitionSource ? $definition->getDefinitions() : (is_array($definition) ? $definition : []) as $id => $entry) {
                $this->declared[] = [(string) $id, $entry];
            }

            parent::addDefinitions(match (true) {
                is_string($definition) => new DefinitionFile($definition, $this->autowiring),
                is_array($definition) => new DefinitionArray($definition, $this->autowiring),
                default => $definition,
            });
        }

        return $this;
    }
}
