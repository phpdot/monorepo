<?php

declare(strict_types=1);

/**
 * The #[ServerListener] classes the installed packages ship, found when the package manifest is built: the server
 * subscribes them without the application naming a folder.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Server;

interface ServerListenersInterface
{
    /**
     * The listener classes of each lifecycle event, as class names only: nothing is loaded before the workers fork.
     *
     * @return array<string, list<string>> event class => listener classes
     */
    public function routes(): array;
}
