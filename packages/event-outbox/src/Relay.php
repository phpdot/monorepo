<?php

declare(strict_types=1);

/**
 * Claims the publications that are due and hands their ids to the transport, highest priority
 * first. A publication the transport would not take stays claimed until its lease runs out,
 * and is then claimed again.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Contracts\Event\PublicationTransportInterface;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\Contract\RelayInterface;

#[Scoped]
#[Binds(RelayInterface::class)]
final readonly class Relay implements RelayInterface
{
    public function __construct(
        private PublicationStoreInterface $store,
        private PublicationTransportInterface $transport,
        private EventOutboxConfig $config = new EventOutboxConfig(),
    ) {}

    public function relay(): int
    {
        $sent = 0;

        foreach ($this->store->claim($this->config->relayBatch) as $publication) {
            $this->transport->publish($publication->id, $publication->priority);
            $sent++;
        }

        return $sent;
    }
}
