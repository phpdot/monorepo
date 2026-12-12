<?php

declare(strict_types=1);

/**
 * Lazily loads commands from the DI container by service id: a command is described from its
 * #[AsCommand] for listing, and built only when it runs.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Console;

use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\Exception\CommandNotFoundException;

final class ContainerCommandLoader implements CommandLoaderInterface
{
    /**
     * Create the loader over the container and its command map.
     *
     * @param ContainerInterface $container PSR-11 container for resolving commands
     * @param array<string, class-string<SymfonyCommand>> $commandMap Command name to class map
     * @param array<string, array{name?: string, description?: string, help?: string}> $modifications
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly array $commandMap,
        private readonly array $modifications = [],
    ) {}

    /**
     * The command by name, as Symfony's LazyCommand described by its #[AsCommand]: listing reads the
     * name, aliases, description and hidden flag without building anything. The command is built from
     * the container only when it runs; one that cannot be built fails alone, with the container's message.
     *
     * @throws CommandNotFoundException If the command is not in the map
     */
    public function get(string $name): SymfonyCommand
    {
        if (!isset($this->commandMap[$name])) {
            throw new CommandNotFoundException(sprintf('Command "%s" does not exist.', $name));
        }

        $declared = self::declared($this->commandMap[$name]);
        $modification = $this->modifications[$name] ?? [];
        $named = $modification['name'] ?? ($declared['name'] !== '' ? $declared['name'] : $name);
        $aliases = $named === $name || in_array($name, $declared['aliases'], true) ? $declared['aliases'] : [...$declared['aliases'], $name];

        return new LazyCommand(
            $named,
            $aliases,
            $modification['description'] ?? $declared['description'],
            $declared['hidden'],
            fn(): SymfonyCommand => $this->build($name),
        );
    }

    /**
     * Check if a command exists in the map.
     */
    public function has(string $name): bool
    {
        return isset($this->commandMap[$name]);
    }

    /**
     * Get all registered command names.
     *
     * @return list<string>
     */
    public function getNames(): array
    {
        return array_keys($this->commandMap);
    }

    /**
     * Resolve the command from the container, the first time it is about to run.
     *
     * @throws CommandNotFoundException If the resolved object is not a command
     */
    private function build(string $name): SymfonyCommand
    {
        $command = $this->container->get($this->commandMap[$name]);

        if (!$command instanceof SymfonyCommand) {
            throw new CommandNotFoundException(sprintf(
                'Command "%s" resolved to "%s" which is not a Symfony Command instance.',
                $name,
                get_debug_type($command),
            ));
        }

        /*
         * Hand the command its resolving container, so its coroutine wrapper
         * can suspend pool timers before the scheduler waits on them — the
         * difference between a command that exits and one that hangs after
         * printing its output.
         */
        if ($command instanceof Command) {
            $command->resolvedFrom($this->container);
        }

        if (isset($this->modifications[$name])) {
            $mod = $this->modifications[$name];

            if (isset($mod['name'])) {
                $command->setName($mod['name']);
            }
            if (isset($mod['description'])) {
                $command->setDescription($mod['description']);
            }
            if (isset($mod['help'])) {
                $command->setHelp($mod['help']);
            }
        }

        return $command;
    }

    /**
     * What a command's #[AsCommand] says of it, read without building it: its own name (an alias
     * in the map still names the command), aliases, description and whether it is hidden.
     *
     * @param class-string<SymfonyCommand> $class
     *
     * @return array{name: string, aliases: list<string>, description: string, hidden: bool}
     */
    private static function declared(string $class): array
    {
        $attribute = new ReflectionClass($class)->getAttributes(AsCommand::class)[0] ?? null;

        if ($attribute === null) {
            return ['name' => '', 'aliases' => [], 'description' => '', 'hidden' => false];
        }

        $command = $attribute->newInstance();
        $names = explode('|', $command->name);
        $hidden = $names[0] === '';

        if ($hidden) {
            array_shift($names);
        }

        $name = (string) array_shift($names);

        return ['name' => $name, 'aliases' => array_values(array_filter($names, static fn(string $alias): bool => $alias !== '')), 'description' => $command->description ?? '', 'hidden' => $hidden];
    }
}
