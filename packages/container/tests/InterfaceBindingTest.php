<?php

declare(strict_types=1);

namespace PHPdot\Container\Tests;

use DI\FactoryInterface;
use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;

use function PHPdot\Container\singleton;

use PHPdot\Container\Testing\TestContextProvider;

use function PHPdot\Container\transient;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class InterfaceBindingTest extends TestCase
{
    private TestContextProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new TestContextProvider();
    }

    // ─── Bug #1: Implementation binding for scoped ───

    #[Test]
    public function scopedInterfaceToImplementation(): void
    {
        $container = $this->build([
            BugTestInterface::class => scoped(BugTestImplementation::class),
        ]);

        $instance = $container->get(BugTestInterface::class);

        self::assertInstanceOf(BugTestImplementation::class, $instance);
    }

    #[Test]
    public function transientInterfaceToImplementation(): void
    {
        $container = $this->build([
            BugTestInterface::class => transient(BugTestImplementation::class),
        ]);

        $a = $container->get(BugTestInterface::class);
        $b = $container->get(BugTestInterface::class);

        self::assertInstanceOf(BugTestImplementation::class, $a);
        self::assertNotSame($a, $b);
    }

    #[Test]
    public function scopedImplementationIsolatedAcrossContexts(): void
    {
        $container = $this->build([
            BugTestInterface::class => scoped(BugTestImplementation::class),
        ]);

        $a = $container->get(BugTestInterface::class);

        $this->provider->newContext();

        $b = $container->get(BugTestInterface::class);

        self::assertNotSame($a, $b);
    }

    // ─── Bug #2: FactoryInterface escape hatch ───

    #[Test]
    public function factoryInterfaceResolvesScoped(): void
    {
        $container = $this->build([
            BugTestInterface::class => scoped(BugTestImplementation::class),
        ]);

        /** @var FactoryInterface $factory */
        $factory = $container->get(FactoryInterface::class);

        $instance = $factory->make(BugTestInterface::class);

        self::assertInstanceOf(BugTestImplementation::class, $instance);
    }

    #[Test]
    public function factoryInterfaceReturnsScopedContainer(): void
    {
        $container = $this->build([]);

        /** @var FactoryInterface $factory */
        $factory = $container->get(FactoryInterface::class);

        self::assertInstanceOf(ScopedContainer::class, $factory);
    }

    // ─── Bug #3: ContainerInterface resolves through ScopedContainer ───

    #[Test]
    public function containerInterfaceReturnsScopedContainer(): void
    {
        $container = $this->build([]);

        /** @var ContainerInterface $resolved */
        $resolved = $container->get(ContainerInterface::class);

        self::assertInstanceOf(ScopedContainer::class, $resolved);
    }

    #[Test]
    public function containerInterfaceCanResolveScoped(): void
    {
        $container = $this->build([
            BugTestInterface::class => scoped(BugTestImplementation::class),
        ]);

        /** @var ContainerInterface $resolved */
        $resolved = $container->get(ContainerInterface::class);

        $instance = $resolved->get(BugTestInterface::class);

        self::assertInstanceOf(BugTestImplementation::class, $instance);
    }

    #[Test]
    public function injectedContainerSeesScoped(): void
    {
        $container = $this->build([
            BugTestInterface::class => scoped(BugTestImplementation::class),
            ServiceWithContainer::class => singleton(),
        ]);

        /** @var ServiceWithContainer $service */
        $service = $container->get(ServiceWithContainer::class);

        self::assertInstanceOf(BugTestImplementation::class, $service->resolve());
    }

    // ─── Helper ───

    /**
     * @param array<string, mixed> $definitions
     */
    private function build(array $definitions): ScopedContainer
    {
        return (new ContainerBuilder())
            ->withContextProvider($this->provider)
            ->withScopeValidation(false)
            ->addDefinitions($definitions)
            ->build();
    }
}

// ─── Test fixtures ───

interface BugTestInterface
{
    public function value(): string;
}

class BugTestImplementation implements BugTestInterface
{
    public function value(): string
    {
        return 'implementation';
    }
}

class ServiceWithContainer
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {}

    public function resolve(): object
    {
        $service = $this->container->get(BugTestInterface::class);
        Assert::assertIsObject($service);

        return $service;
    }
}
