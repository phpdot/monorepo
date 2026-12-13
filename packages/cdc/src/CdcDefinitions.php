<?php

declare(strict_types=1);

/**
 * The drain's listeners: from what `optimize` kept, else a scan of the folders config/cdc.php names.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Cdc\Exception\InvalidListenerException;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;

#[Definitions]
final class CdcDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $cdc = $config->dto('cdc', CdcConfig::class);

        return [
            ChangeListeners::class => singleton(static function () use ($cdc, $manifest): ChangeListeners {
                $kept = KeptDiscovery::found($manifest, ChangeListenerClasses::NAME, $cdc->paths);

                if ($kept === null) {
                    return new ChangeListeners($cdc);
                }

                $classes = [];

                foreach ($kept as $class) {
                    $classes[] = is_string($class) && class_exists($class) ? $class : throw InvalidListenerException::kept();
                }

                return new ChangeListeners($cdc, $classes);
            }),
        ];
    }
}
