<?php

declare(strict_types=1);

/**
 * Rebuilds the packages in $argv[1] as an application without phpdot/server would: no PHPdot\Server class loads.
 * $argv[2] is the autoloader the test itself runs under.
 * Prints the server listener routes the build produced, as JSON.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Server\ServerListenersInterface;
use PHPdot\Package\PackageManager;

require $argv[2] ?? '';

foreach (spl_autoload_functions() as $loader) {
    spl_autoload_unregister($loader);
    spl_autoload_register(static function (string $class) use ($loader): void {
        if (!str_starts_with($class, 'PHPdot\\Server\\')) {
            $loader($class);
        }
    });
}

$base = $argv[1] ?? '';
$manager = new PackageManager($base);
$manager->rebuild();
$listeners = $manager->load(new ContainerBuilder(), new Configuration($base . '/config'))->build()->get(ServerListenersInterface::class);

echo json_encode($listeners instanceof ServerListenersInterface ? $listeners->routes() : null, JSON_THROW_ON_ERROR);
