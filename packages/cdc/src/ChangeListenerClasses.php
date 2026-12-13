<?php

declare(strict_types=1);

/**
 * Finds the classes marked #[OnChange] in the folders config/cdc.php names. `optimize` keeps the list; the drain's
 * listeners are then read from those classes without scanning.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

use PHPdot\Attribute\Scanner;
use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\DiscoveryInterface;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;

final readonly class ChangeListenerClasses implements DiscoveryInterface
{
    public const string NAME = 'cdc.listeners';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return array{paths: list<string>, found: array<mixed>}
     */
    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $paths = $config->dto('cdc', CdcConfig::class)->paths;
        $classes = [];

        foreach (new Scanner()->scan($paths)->findClassAttributes(OnChange::class) as $found) {
            $classes[] = $found->class;
        }

        return KeptDiscovery::of($paths, array_values(array_unique($classes)));
    }
}
