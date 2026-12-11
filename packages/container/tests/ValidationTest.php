<?php

declare(strict_types=1);

namespace PHPdot\Container\Tests;

use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\scoped;
use function PHPdot\Container\singleton;

use PHPdot\Container\Testing\TestContextProvider;
use PHPdot\Container\Validation\ScopeMismatchException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ValidationTest extends TestCase
{
    #[Test]
    public function singletonDependingOnScopedThrows(): void
    {
        $this->expectException(ScopeMismatchException::class);

        (new ContainerBuilder())
            ->withContextProvider(new TestContextProvider())
            ->withScopeValidation(true)
            ->addDefinitions([
                SingletonService::class => singleton(),
                ScopedDependency::class => scoped(),
            ])
            ->build();
    }

    #[Test]
    public function scopedDependingOnSingletonAllowed(): void
    {
        $this->expectNotToPerformAssertions();

        $container = (new ContainerBuilder())
            ->withContextProvider(new TestContextProvider())
            ->withScopeValidation(true)
            ->addDefinitions([
                ScopedWithSingletonDep::class => scoped(),
                SingletonDep::class => singleton(),
            ])
            ->build();
    }

    #[Test]
    public function validationCanBeDisabled(): void
    {
        $this->expectNotToPerformAssertions();

        // Should not throw even with invalid dependencies
        $container = (new ContainerBuilder())
            ->withContextProvider(new TestContextProvider())
            ->withScopeValidation(false)
            ->addDefinitions([
                SingletonService::class => singleton(),
                ScopedDependency::class => scoped(),
            ])
            ->build();
    }
}

// Test classes for validation

class ScopedDependency {}

class SingletonService
{
    public function __construct(public readonly ScopedDependency $dep) {}
}

class SingletonDep {}

class ScopedWithSingletonDep
{
    public function __construct(public readonly SingletonDep $dep) {}
}
