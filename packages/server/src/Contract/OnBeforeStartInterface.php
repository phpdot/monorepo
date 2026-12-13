<?php

declare(strict_types=1);

/**
 * Invoked in the master process before the server forks its workers.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Contract;

use PHPdot\Server\Server;

interface OnBeforeStartInterface
{
    /**
     * @param Server $server
     *
     * @return void
     */
    public function onBeforeStart(Server $server): void;
}
