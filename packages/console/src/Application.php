<?php

declare(strict_types=1);

/**
 * The PHPdot console application — attribute-discovered commands on Symfony Console.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Console;

use PHPdot\Console\Cache\CommandCache;
use PHPdot\Console\Discovery\CommandDiscovery;
use PHPdot\Console\Exception\ConsoleException;
use PHPdot\Pool\PoolRegistry;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

final class Application
{
    private readonly SymfonyApplication $symfony;

    private readonly null|CommandCache $cache;

    /**
     * @var array<string, class-string<SymfonyCommand>>
     */
    private array $commandMap = [];

    /**
     * @var array<string, array{name?: string, description?: string, help?: string}>
     */
    private array $modifications = [];

    /**
     * Create the application over its config, optionally with an explicit command cache.
     *
     * @param ContainerInterface|null $container PSR-11 container for resolving commands
     * @param CommandCache|null $cache Explicit cache; otherwise built from
     *                                 `$config->cachePath` when that is non-empty
     */
    public function __construct(
        ConsoleConfig $config = new ConsoleConfig(),
        private readonly null|ContainerInterface $container = null,
        null|CommandCache $cache = null,
    ) {
        $this->symfony = new SymfonyApplication($config->name, $config->version);
        $this->cache = $cache ?? ($config->cachePath !== '' ? new CommandCache($config->cachePath) : null);

        /**
         * Built-in, registered unconditionally and NEVER discovered or
         * cached: the command that fixes a stale cache must not be hidden
         * by one.
         */
        $this->symfony->addCommand(new ClearCommand($this->cache));
    }

    /**
     * Discover commands in the given directories.
     *
     * @param list<string> $directories Directories to scan
     * @param bool $forceRescan Ignore cache and rescan
     *
     * @return self
     */
    public function discover(array $directories, bool $forceRescan = false): self
    {
        $discovered = null;

        if (!$forceRescan && $this->cache !== null && $this->cache->has()) {
            $discovered = $this->cache->read();
        }

        if ($discovered === null) {
            $discovery = new CommandDiscovery();
            $discovered = $discovery->discover($directories);

            if ($this->cache !== null) {
                $this->cache->write($discovered);
            }
        }

        /**
         * @var array<string, class-string<SymfonyCommand>> $discovered
         */
        foreach ($discovered as $name => $class) {
            $this->commandMap[$name] = $class;
        }

        $this->wireCommands();

        return $this;
    }

    /**
     * Register command classes by their class names.
     *
     * @param list<class-string<SymfonyCommand>> $classes
     *
     * @return Application
     */
    public function register(array $classes): self
    {
        foreach ($classes as $class) {
            $reflection = new ReflectionClass($class);
            $attributes = $reflection->getAttributes(AsCommand::class);

            if ($attributes === []) {
                continue;
            }

            $attribute = $attributes[0]->newInstance();

            foreach (explode('|', $attribute->name) as $name) {
                if ($name !== '') {
                    $this->commandMap[$name] = $class;
                }
            }
        }

        $this->wireCommands();

        return $this;
    }

    /**
     * Add a command instance directly.
     *
     * @param SymfonyCommand $command
     *
     * @return Application
     */
    public function add(SymfonyCommand $command): self
    {
        $this->symfony->addCommand($command);

        return $this;
    }

    /**
     * Add an alternate name for a discovered command. Both names resolve to
     * the same class — the original name keeps working.
     *
     * Useful for shortcuts (`container:list` → `c:l`) and brand customisation.
     *
     * @param string $from
     * @param string $to
     *
     * @return Application
     */
    public function alias(string $from, string $to): self
    {
        if (!isset($this->commandMap[$from])) {
            throw new ConsoleException(sprintf('Cannot alias unknown command "%s".', $from));
        }

        if (isset($this->commandMap[$to]) && $this->commandMap[$to] !== $this->commandMap[$from]) {
            throw new ConsoleException(sprintf(
                'Cannot alias "%s" → "%s": "%s" already exists for a different command.',
                $from,
                $to,
                $to,
            ));
        }

        $this->commandMap[$to] = $this->commandMap[$from];
        $this->wireCommands();

        return $this;
    }

    /**
     * Replace a command's name. The old name no longer resolves; only the new
     * name works. Useful for collision resolution between packages.
     *
     * @param string $from
     * @param string $to
     *
     * @return Application
     */
    public function rename(string $from, string $to): self
    {
        if (!isset($this->commandMap[$from])) {
            throw new ConsoleException(sprintf('Cannot rename unknown command "%s".', $from));
        }

        if (isset($this->commandMap[$to])) {
            throw new ConsoleException(sprintf(
                'Cannot rename "%s" → "%s": "%s" already exists.',
                $from,
                $to,
                $to,
            ));
        }

        $this->commandMap[$to] = $this->commandMap[$from];
        unset($this->commandMap[$from]);

        $this->modifications[$to] = ($this->modifications[$from] ?? []) + ['name' => $to];

        if (isset($this->modifications[$from])) {
            unset($this->modifications[$from]);
        }

        $this->wireCommands();

        return $this;
    }

    /**
     * Override a command's metadata (description, help). Does not change the
     * command's name — use `rename()` for that.
     *
     * @param ?string $description
     * @param ?string $help
     * @param string $name
     *
     * @return Application
     */
    public function override(string $name, null|string $description = null, null|string $help = null): self
    {
        if (!isset($this->commandMap[$name])) {
            throw new ConsoleException(sprintf('Cannot override unknown command "%s".', $name));
        }

        $existing = $this->modifications[$name] ?? [];

        if ($description !== null) {
            $existing['description'] = $description;
        }
        if ($help !== null) {
            $existing['help'] = $help;
        }

        $this->modifications[$name] = $existing;
        $this->wireCommands();

        return $this;
    }

    /**
     * Run the application.
     *
     * @param ?InputInterface $input
     * @param ?OutputInterface $output
     *
     * @return int
     */
    public function run(null|InputInterface $input = null, null|OutputInterface $output = null): int
    {
        $exit = $this->symfony->run($input, $output);

        $this->releasePools();

        return $exit;
    }

    /**
     * Unpin the event loop from any pool timers the command built.
     *
     * A command that resolves a pooled connection starts the pool's idle and
     * heartbeat ticks — and nothing on the console path ever suspends them
     * (the server suspends pools on worker exit; a CLI has no worker). The
     * ticks hold the process open after the command answers, and the shell
     * hangs on a command that already printed its output. Suspending — never
     * closing — matches the worker-exit behavior: connections stay valid for
     * anything still reading them, and the OS reclaims them at exit.
     *
     * Soft-coupled: a no-op without phpdot/pool or without a registry in the
     * container.
     *
     * @return void
     */
    private function releasePools(): void
    {
        if ($this->container === null || !class_exists(PoolRegistry::class)) {
            return;
        }

        if (!$this->container->has(PoolRegistry::class)) {
            return;
        }

        $registry = $this->container->get(PoolRegistry::class);

        if ($registry instanceof PoolRegistry) {
            $registry->suspendAll();
        }
    }

    /**
     * Call a command programmatically and return its exit code.
     *
     * @param array<string, mixed> $arguments
     * @param string $commandName
     * @param ?OutputInterface $output
     *
     * @return int
     */
    public function call(string $commandName, array $arguments = [], null|OutputInterface $output = null): int
    {
        $command = $this->symfony->find($commandName);
        $input = new ArrayInput($arguments);

        return $command->run($input, $output ?? new BufferedOutput());
    }

    /**
     * Get the underlying Symfony Application instance.
     *
     * @return SymfonyApplication
     */
    public function getSymfonyApplication(): SymfonyApplication
    {
        return $this->symfony;
    }

    /**
     * Wire commands.
     *
     * @return void
     */
    private function wireCommands(): void
    {
        if ($this->container !== null) {
            $loader = new ContainerCommandLoader($this->container, $this->commandMap, $this->modifications);
            $this->symfony->setCommandLoader($loader);

            return;
        }

        $instances = [];

        foreach ($this->commandMap as $name => $class) {
            $command = new $class();
            $command->setName($name);
            $this->applyModifications($name, $command);
            $instances[$name] = $command;
        }

        $this->symfony->setCommandLoader(new InstanceCommandLoader($instances));
    }

    /**
     * Apply modifications.
     *
     * @param string $name
     * @param SymfonyCommand $command
     *
     * @return void
     */
    private function applyModifications(string $name, SymfonyCommand $command): void
    {
        if (!isset($this->modifications[$name])) {
            return;
        }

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
}
