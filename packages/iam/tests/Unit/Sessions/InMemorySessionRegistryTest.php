<?php

declare(strict_types=1);

/**
 * The in-memory registry meets the registry contract.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Sessions;

use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use PHPdot\Iam\Tests\Support\InMemorySessionRegistry;
use PHPdot\Iam\Tests\Support\SessionRegistryContract;

final class InMemorySessionRegistryTest extends SessionRegistryContract
{
    private InMemorySessionRegistry|null $registry = null;

    protected function registry(): SessionRegistryInterface
    {
        return $this->registry ??= new InMemorySessionRegistry($this->clock, new IamConfig());
    }
}
