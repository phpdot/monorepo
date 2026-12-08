<?php

declare(strict_types=1);

/**
 * The in-memory store keeps the same rules as the database one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Unit;

use PHPdot\Contracts\Event\Publication;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\Store\InMemoryPublicationStore;
use PHPdot\EventOutbox\Tests\Support\PublicationStoreContract;

final class InMemoryPublicationStoreTest extends PublicationStoreContract
{
    private InMemoryPublicationStore $memory;

    protected function createStore(EventOutboxConfig $config): PublicationStoreInterface
    {
        return $this->memory = new InMemoryPublicationStore($config);
    }

    protected function elapse(int $seconds): void
    {
        $this->memory->advance($seconds);
    }

    protected function find(string $id): Publication|null
    {
        return $this->memory->find($id);
    }
}
