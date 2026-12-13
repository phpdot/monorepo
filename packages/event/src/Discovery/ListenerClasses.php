<?php

declare(strict_types=1);

/**
 * Finds the project's classes marked #[Listener] in the folders config/event.php names. `optimize` keeps the list;
 * the listeners are then read from those classes without scanning the folders.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Discovery;

use PHPdot\Attribute\Scanner;
use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\DiscoveryInterface;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Event\Attribute\Listener;
use PHPdot\Event\Config\EventConfig;
use PHPdot\Event\Exception\EventException;

final readonly class ListenerClasses implements DiscoveryInterface
{
    public const string NAME = 'event.listeners';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @throws EventException When a configured folder does not exist
     *
     * @return array{paths: list<string>, found: array<mixed>}
     */
    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $directories = $config->dto('event', EventConfig::class)->paths;

        foreach ($directories as $directory) {
            if (!is_dir($directory)) {
                throw new EventException("The listener directory '{$directory}' does not exist");
            }
        }

        $classes = [];

        foreach (new Scanner()->scan($directories)->findClassAttributes(Listener::class) as $result) {
            $classes[] = $result->class;
        }

        return KeptDiscovery::of($directories, array_values(array_unique($classes)));
    }
}
