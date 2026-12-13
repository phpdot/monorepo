<?php

declare(strict_types=1);

/**
 * The console: every command installed packages ship, found through the manifest, and the project's own from the
 * folders config/console.php names, or from what `optimize` kept.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Console;

use PHPdot\Console\Discovery\ProjectCommands;
use PHPdot\Console\Exception\ConsoleException;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

#[Definitions]
final class ConsoleDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $console = $config->dto('console', ConsoleConfig::class);
        $packaged = [];

        foreach ($manifest->attributed(AsCommand::class) as $class) {
            if (is_subclass_of($class, SymfonyCommand::class)) {
                $packaged[] = $class;
            }
        }

        return [
            Application::class => singleton(static function (ContainerInterface $c) use ($console, $packaged, $manifest): Application {
                $application = new Application($console, $c)->register($packaged);
                try {
                    $kept = KeptDiscovery::found($manifest, ProjectCommands::NAME, $console->paths);
                } catch (RuntimeException $stale) {
                    throw new ConsoleException($stale->getMessage() . ' php dot needs the console: use vendor/bin/package optimize:clear.', 0, $stale);
                }

                if ($kept === null) {
                    return $console->paths === [] ? $application : $application->discover($console->paths);
                }

                $classes = [];

                foreach ($kept as $class) {
                    $classes[] = is_string($class) && is_subclass_of($class, SymfonyCommand::class) ? $class : throw new ConsoleException('The commands optimize kept name a class that is no longer a command: run vendor/bin/package optimize:clear (php dot needs the console), then optimize again.');
                }

                return $application->register(array_values(array_unique($classes)));
            }),
        ];
    }
}
