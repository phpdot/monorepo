<?php

declare(strict_types=1);

/**
 * Finds the project's commands in the folders config/console.php names, as command name to class. `optimize` keeps
 * the map; the console registers it without scanning.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Console\Discovery;

use PHPdot\Console\ConsoleConfig;
use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\DiscoveryInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

final readonly class ProjectCommands implements DiscoveryInterface
{
    public const string NAME = 'console.commands';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return array<string, class-string<SymfonyCommand>>
     */
    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        return new CommandDiscovery()->discover($config->dto('console', ConsoleConfig::class)->paths);
    }
}
