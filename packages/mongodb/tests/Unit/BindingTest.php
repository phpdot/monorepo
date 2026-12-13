<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\MongoDB\Tests\Unit;

use PHPdot\Container\Attribute\Singleton;
use PHPdot\MongoDB\MongoConnection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class BindingTest extends TestCase
{
    #[Test]
    public function aWorkerKeepsOneClient(): void
    {
        self::assertCount(1, new ReflectionClass(MongoConnection::class)->getAttributes(Singleton::class));
    }
}
