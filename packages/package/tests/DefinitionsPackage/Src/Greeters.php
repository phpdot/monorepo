<?php

declare(strict_types=1);

/**
 * A fixture provider: one greeter per name in config/greeters.php, the first as Greeter itself
 * and every other as greeter.<name>, the way a client package binds its named connections.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\DefinitionsPackage\Src;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Package\Tests\DiPackage\Src\Greeter;

#[Definitions]
final class Greeters implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $definitions = [];
        $first = true;

        foreach ($config->section('greeters') as $name => $greeting) {
            $text = is_string($greeting) ? $greeting : '';
            $id = $first ? Greeter::class : 'greeter.' . $name;
            $definitions[$id] = singleton(static fn(): Greeter => new Greeter($text));
            $first = false;
        }

        return $definitions;
    }
}
