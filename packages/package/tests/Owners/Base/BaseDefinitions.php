<?php

declare(strict_types=1);

/**
 * A test package's definitions provider.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\Owners\Base;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Package\Tests\DiPackage\Src\Greeter;

#[Definitions]
final class BaseDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $cached = $manifest->cached('greetings');

        return [
            'shared' => singleton(static fn(): Greeter => new Greeter('from base')),
            'base.cached' => singleton(static fn(): Greeter => new Greeter($cached === null ? 'scanned' : 'cached')),
            'base.environment' => singleton(static fn(): Greeter => new Greeter($config->environment())),
        ];
    }
}
