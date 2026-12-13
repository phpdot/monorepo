<?php

declare(strict_types=1);

/**
 * Where the routes are found and where the site lives, from config/routing.php.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Config;

use PHPdot\Container\Attribute\Config;

#[Config('routing')]
final readonly class RoutingConfig
{
    /**
     * @param string $url The address people open the site at (`https://example.com`), which absolute URLs start
     *                    with; empty, the router builds paths only
     * @param string $basePath The path the site is mounted under, when it is not the host's root
     * @param list<string> $paths The absolute folders scanned for route providers
     * @param bool $uniqueNames Whether two routes sharing a name stop the boot
     */
    public function __construct(
        public string $url = '',
        public string $basePath = '',
        public array $paths = [],
        public bool $uniqueNames = true,
    ) {}
}
