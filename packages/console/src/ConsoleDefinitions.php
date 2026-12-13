<?php

declare(strict_types=1);

/**
 * The console: every command installed packages ship, found through the manifest, and the project's own from the
 * folders config/console.php names.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Console;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use Psr\Container\ContainerInterface;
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
            Application::class => singleton(static function (ContainerInterface $c) use ($console, $packaged): Application {
                $application = new Application($console, $c)->register($packaged);

                return $console->paths === [] ? $application : $application->discover($console->paths);
            }),
        ];
    }
}
