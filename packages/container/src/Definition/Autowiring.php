<?php

declare(strict_types=1);

/**
 * PHP-DI's autowiring, completed: PHP-DI skips every optional constructor parameter, so one with a default never
 * receives what the container has for its type. Values set with constructorParameter() still win.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Definition;

use DI\Attribute\Inject as PhpDiInject;
use DI\Definition\FactoryDefinition;
use DI\Definition\ObjectDefinition;
use DI\Definition\ObjectDefinition\MethodInjection;
use DI\Definition\Source\AttributeBasedAutowiring;
use DI\Definition\Source\Autowiring as PhpDiAutowiring;
use DI\Definition\Source\DefinitionSource;
use DI\Definition\Source\NoAutowiring;
use DI\Definition\Source\ReflectionBasedAutowiring;
use PHPdot\Container\Exception\ContainerException;
use PHPdot\Container\ScopedContainer;
use Psr\Container\ContainerInterface;
use ReflectionClass;

final class Autowiring implements DefinitionSource, PhpDiAutowiring
{
    /**
     * The name PHP-DI gives a definition written inside another one.
     */
    private const string NESTED = '<nested definition>';

    /**
     * The factory behind each constructor parameter left to the container.
     */
    public const array ARGUMENT = [self::class, 'argument'];

    private PhpDiAutowiring $source;

    public function __construct()
    {
        $this->source = new ReflectionBasedAutowiring();
    }

    /**
     * Follow PHP-DI's own switches: attributes, reflection, or no autowiring at all.
     *
     * @param bool $attributes
     * @param bool $reflection
     *
     * @return void
     */
    public function read(bool $attributes, bool $reflection): void
    {
        $this->source = match (true) {
            $attributes => new AttributeBasedAutowiring(),
            $reflection => new ReflectionBasedAutowiring(),
            default => new NoAutowiring(),
        };
    }

    /**
     * The factory behind a constructor parameter, run while PHP-DI builds the object.
     *
     * @param ContainerInterface $container
     * @param string $id
     * @param class-string $class
     * @param string $parameter
     *
     * @return mixed
     */
    public static function argument(ContainerInterface $container, string $id, string $class, string $parameter): mixed
    {
        if (!$container instanceof ScopedContainer) {
            throw new ContainerException("Cannot autowire parameter \${$parameter} of {$class}: PHP-DI is not wrapped by the scoped container.");
        }

        return $container->argument($id, $class, $parameter);
    }

    /**
     * Autowire a definition, then leave each parameter nobody wrote a value for to the container at the moment of building.
     *
     * @param string $name
     * @param ObjectDefinition|null $definition
     *
     * @return ObjectDefinition|null
     */
    public function autowire(string $name, ObjectDefinition|null $definition = null): ObjectDefinition|null
    {
        $written = $definition?->getConstructorInjection()?->getParameters() ?? [];
        $definition = $this->source->autowire($name, $definition);
        $class = $definition?->getClassName() ?? '';

        if ($definition === null || !class_exists($class)) {
            return $definition;
        }

        $constructor = new ReflectionClass($class)->getConstructor();

        if ($constructor === null || !$constructor->isPublic()) {
            return $definition;
        }

        $arguments = $definition->getConstructorInjection()?->getParameters() ?? [];
        $attributes = $this->source instanceof AttributeBasedAutowiring;
        $listed = $attributes && ($constructor->getAttributes(PhpDiInject::class)[0] ?? null)?->getArguments() > [];

        foreach ($constructor->getParameters() as $index => $parameter) {
            $named = $listed || ($attributes && $parameter->getAttributes(PhpDiInject::class) !== []);

            if (array_key_exists($index, $written) || ($named && array_key_exists($index, $arguments)) || !Dependency::possible($parameter)) {
                continue;
            }

            $arguments[$index] = new FactoryDefinition('', self::ARGUMENT, [
                'id' => in_array($name, ['', self::NESTED], true) ? $class : $name,
                'class' => $class,
                'parameter' => $parameter->getName(),
            ]);
        }

        $definition->setConstructorInjection(MethodInjection::constructor($arguments));

        return $definition;
    }

    /**
     * The definition of an unregistered class, or null when autowiring is off.
     *
     * @param string $name
     *
     * @return ObjectDefinition|null
     */
    public function getDefinition(string $name): ObjectDefinition|null
    {
        return $this->source instanceof NoAutowiring ? null : $this->autowire($name);
    }

    /**
     * Autowiring cannot list what it could build.
     *
     * @return array<string, \DI\Definition\Definition>
     */
    public function getDefinitions(): array
    {
        return [];
    }
}
