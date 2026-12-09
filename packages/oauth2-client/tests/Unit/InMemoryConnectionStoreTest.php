<?php

declare(strict_types=1);

/**
 * The in-memory store meets the store contract.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Unit;

use PHPdot\OAuth2\Client\Contract\ConnectionStoreInterface;
use PHPdot\OAuth2\Client\Store\InMemoryConnectionStore;
use PHPdot\OAuth2\Client\Tests\Support\ConnectionStoreContract;

final class InMemoryConnectionStoreTest extends ConnectionStoreContract
{
    private InMemoryConnectionStore|null $store = null;

    protected function store(): ConnectionStoreInterface
    {
        return $this->store ??= new InMemoryConnectionStore();
    }

    protected function another(): ConnectionStoreInterface
    {
        return $this->store();
    }
}
