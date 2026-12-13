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
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;

final readonly class ProjectCommands implements DiscoveryInterface
{
    public const string NAME = 'console.commands';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return array{paths: list<string>, found: array<mixed>}
     */
    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $paths = $config->dto('console', ConsoleConfig::class)->paths;

        return KeptDiscovery::of($paths, new CommandDiscovery()->discover($paths));
    }
}
