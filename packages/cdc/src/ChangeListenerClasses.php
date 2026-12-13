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
use PHPdot\Contracts\Package\ManifestInterface;

final readonly class ChangeListenerClasses implements DiscoveryInterface
{
    public const string NAME = 'cdc.listeners';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<class-string>
     */
    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $classes = [];

        foreach (new Scanner()->scan($config->dto('cdc', CdcConfig::class)->paths)->findClassAttributes(OnChange::class) as $found) {
            $classes[] = $found->class;
        }

        return array_values(array_unique($classes));
    }
}
