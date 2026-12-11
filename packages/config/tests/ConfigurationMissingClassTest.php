<?php

declare(strict_types=1);

/**
 * Configuration::dto() given a class that does not exist throws instead of hydrating anything.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Config\Tests;

use PHPdot\Config\Configuration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionException;

final class ConfigurationMissingClassTest extends TestCase
{
    #[Test]
    public function dtoThrowsForNonExistentClass(): void
    {
        $config = new Configuration(
            path: __DIR__ . '/Fixtures/config',
        );

        $this->expectException(ReflectionException::class);

        $config->dto('app', 'NonExistent\\ClassName');
    }
}
