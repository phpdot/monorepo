<?php

declare(strict_types=1);

/**
 * Says, once the first worker runs, that the server turned worker recycling off because it holds
 * connections that outlive a request. The decision is taken in the master before the fork,
 * where nothing may be written through a tracer.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Listener;

use PHPdot\Server\Contract\OnWorkerStartInterface;
use PHPdot\Server\Server;

final class RecyclingNotice implements OnWorkerStartInterface
{
    /**
     * @param list<string> $reasons Why connections outlive requests here
     * @param int $maxWaitTime The drain window the server settled on, in seconds
     */
    public function __construct(
        private readonly array $reasons,
        private readonly int $maxWaitTime,
    ) {}

    public function onWorkerStart(Server $server, int $workerId): void
    {
        if ($workerId !== 0) {
            return;
        }

        $server->tracer()->channel('http')->info('server.recycling_disabled', [
            'reasons' => $this->reasons,
            'max_request' => 0,
            'max_wait_time' => $this->maxWaitTime,
            'fix' => 'override() forces different values',
        ]);
    }
}
