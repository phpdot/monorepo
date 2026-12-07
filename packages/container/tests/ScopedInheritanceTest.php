<?php

declare(strict_types=1);

/**
 * Scoped inheritance contract: only an entry marked inherit asks the provider for an ancestor's instance.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Tests;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Context\ArrayContext;
use PHPdot\Container\Definition\ScopedDefinition;
use PHPdot\Container\Exception\ContainerException;
use PHPdot\Container\Scope;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;
use PHPdot\Container\Tests\Fixtures\Attribute\InheritedScopedFixture;
use PHPdot\Container\Tests\Fixtures\Attribute\ScopedFixture;
use PHPdot\Contracts\Container\ContextAncestryInterface;
use PHPdot\Contracts\Container\ContextInterface;
use PHPdot\Contracts\Container\ContextProviderInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ScopedInheritanceTest extends TestCase
{
    #[Test]
    public function anInheritedEntryIsReadFromTheAncestor(): void
    {
        $ancestors = new ScopedInheritanceAncestry(['holder' => $held = new stdClass()]);
        $container = $this->container($ancestors, ['holder' => scoped(static fn(): stdClass => new stdClass(), inherit: true)]);

        self::assertSame($held, $container->get('holder'));
    }

    #[Test]
    public function theAncestorIsAskedOncePerContext(): void
    {
        $ancestors = new ScopedInheritanceAncestry(['holder' => new stdClass()]);
        $container = $this->container($ancestors, ['holder' => scoped(static fn(): stdClass => new stdClass(), inherit: true)]);

        $first = $container->get('holder');
        $second = $container->get('holder');

        self::assertSame($first, $second);
        self::assertSame(['holder'], $ancestors->asked);
    }

    #[Test]
    public function anInheritedEntryNoAncestorHoldsIsBuiltFresh(): void
    {
        $ancestors = new ScopedInheritanceAncestry([]);
        $container = $this->container($ancestors, ['holder' => scoped(static fn(): stdClass => new stdClass(), inherit: true)]);

        self::assertInstanceOf(stdClass::class, $container->get('holder'));
        self::assertSame(['holder'], $ancestors->asked);
    }

    #[Test]
    public function anEntryNotMarkedInheritNeverAsksTheAncestor(): void
    {
        $ancestors = new ScopedInheritanceAncestry(['connection' => $held = new stdClass()]);
        $container = $this->container($ancestors, ['connection' => scoped(static fn(): stdClass => new stdClass())]);

        self::assertNotSame($held, $container->get('connection'));
        self::assertSame([], $ancestors->asked);
    }

    #[Test]
    public function anAutowiredClassWithoutADefinitionNeverAsksTheAncestor(): void
    {
        $ancestors = new ScopedInheritanceAncestry([stdClass::class => $held = new stdClass()]);
        $container = $this->container($ancestors, []);

        self::assertNotSame($held, $container->get(stdClass::class));
        self::assertSame([], $ancestors->asked);
    }

    #[Test]
    public function theAttributeMarksAScannedClassInherited(): void
    {
        $ancestors = new ScopedInheritanceAncestry([
            InheritedScopedFixture::class => $marked = new InheritedScopedFixture(),
            ScopedFixture::class => $plain = new ScopedFixture(),
        ]);
        $container = new ContainerBuilder()
            ->withContextProvider($ancestors)
            ->scanAttributesIn(__DIR__ . '/Fixtures/Attribute')
            ->build();

        self::assertSame($marked, $container->get(InheritedScopedFixture::class));
        self::assertNotSame($plain, $container->get(ScopedFixture::class));
    }

    #[Test]
    public function aMarkedClassThatWasNeverScannedIsNotInherited(): void
    {
        $ancestors = new ScopedInheritanceAncestry([InheritedScopedFixture::class => $held = new InheritedScopedFixture()]);
        $container = $this->container($ancestors, []);

        self::assertNotSame($held, $container->get(InheritedScopedFixture::class));
        self::assertSame([], $ancestors->asked);
    }

    #[Test]
    public function theAttributeDoesNotInheritByDefault(): void
    {
        self::assertFalse(new Scoped()->inherit);
        self::assertTrue(new Scoped(inherit: true)->inherit);
    }

    #[Test]
    public function aProviderWithoutAncestryBuildsAnInheritedEntryFresh(): void
    {
        $container = new ContainerBuilder()
            ->addDefinitions(['holder' => scoped(static fn(): stdClass => new stdClass(), inherit: true)])
            ->build();

        self::assertSame($container->get('holder'), $container->get('holder'));
    }

    #[Test]
    public function onlyAScopedEntryCanBeInherited(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Only a scoped entry can be inherited by child execution units.');

        new ScopedDefinition(Scope::SINGLETON, inherit: true);
    }

    #[Test]
    public function anInheritedEntryCannotHaveADestroyCallback(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('An inherited entry cannot have a destroy callback');

        scoped(static fn(): stdClass => new stdClass(), onDestroy: static function (): void {}, inherit: true);
    }

    /**
     * @param array<string, mixed> $definitions
     */
    private function container(ScopedInheritanceAncestry $ancestors, array $definitions): ScopedContainer
    {
        return new ContainerBuilder()->withContextProvider($ancestors)->addDefinitions($definitions)->build();
    }
}

final class ScopedInheritanceAncestry implements ContextProviderInterface, ContextAncestryInterface
{
    /**
     * @var list<string> The entries the container asked an ancestor for, in order.
     */
    public array $asked = [];

    private readonly ArrayContext $context;

    /**
     * @param array<string, object> $held What the ancestors hold.
     */
    public function __construct(
        private readonly array $held,
    ) {
        $this->context = new ArrayContext();
    }

    public function getContext(): ContextInterface
    {
        return $this->context;
    }

    public function inherited(string $id): object|null
    {
        $this->asked[] = $id;

        return $this->held[$id] ?? null;
    }
}
