<?php

declare(strict_types=1);

/**
 * ServerStarting — the master is about to fork its workers. What a listener builds here (a Swoole\Table) is shared
 * by every worker. Its listener and everything it loads are frozen into every worker generation, so only package
 * code listens; a throwing listener stops the start.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Event;

use PHPdot\Server\Server;

final readonly class ServerStarting
{
    /**
     * @param Server $server The server about to start
     */
    public function __construct(
        public Server $server,
    ) {}
}
