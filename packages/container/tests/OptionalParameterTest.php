<?php

declare(strict_types=1);

namespace PHPdot\Container\Tests;

use Closure;
use DateTimeImmutable;
use Exception;
use PHPdot\Container\Attribute\Inject;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Exception\ContainerException;

use function PHPdot\Container\optional;
use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;

use function PHPdot\Container\singleton;
use function PHPdot\Container\transient;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * An optional constructor parameter: what is bound for its type, else its default; never the default in place of
 * a bound service that fails. The same for every way the container builds an object.
 */
final class OptionalParameterTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function waysToBuild(): iterable
    {
        yield 'singleton' => [singleton(OptionalConsumer::class)];
        yield 'scoped' => [scoped(OptionalConsumer::class)];
        yield 'transient' => [transient(OptionalConsumer::class)];
        yield 'PHP-DI definition' => [\DI\autowire(OptionalConsumer::class)];
    }

    #[Test]
    #[DataProvider('waysToBuild')]
    public function aBoundTypeIsInjected(mixed $way): void
    {
        $container = $this->build(['consumer' => $way, Gate::class => singleton(StrictGate::class)]);

        self::assertSame($container->get(Gate::class), $this->consumer($container)->gate);
    }

    #[Test]
    #[DataProvider('waysToBuild')]
    public function anUnboundTypeLeavesTheDefault(mixed $way): void
    {
        $consumer = $this->consumer($this->build(['consumer' => $way]));

        self::assertInstanceOf(OpenGate::class, $consumer->gate);
        self::assertNull($consumer->nullable);
    }

    #[Test]
    #[DataProvider('waysToBuild')]
    public function aBoundTypeThatFailsToBuildThrows(mixed $way): void
    {
        $container = $this->build([
            'consumer' => $way,
            Gate::class => singleton(static fn(): Gate => throw new RuntimeException('the gate is broken')),
        ]);

        $this->expectExceptionMessage('the gate is broken');
        $container->get('consumer');
    }

    #[Test]
    #[DataProvider('waysToBuild')]
    public function anAutowirableClassIsInjectedThoughNobodyBoundIt(mixed $way): void
    {
        self::assertInstanceOf(StrictGate::class, $this->consumer($this->build(['consumer' => $way]))->strict);
    }

    #[Test]
    #[DataProvider('waysToBuild')]
    public function aValueIsNeverInvented(mixed $way): void
    {
        $consumer = $this->consumer($this->build(['consumer' => $way]));

        self::assertNull($consumer->since);
        self::assertNull($consumer->callback);
        self::assertNull($consumer->needsText);
        self::assertSame(7, $consumer->count);
    }

    #[Test]
    #[DataProvider('waysToBuild')]
    public function aUnionReceivesItsFirstBoundMember(mixed $way): void
    {
        $container = $this->build(['consumer' => $way, OtherGate::class => singleton(PlainOtherGate::class)]);

        self::assertInstanceOf(PlainOtherGate::class, $this->consumer($container)->either);
    }

    #[Test]
    public function aMissingDependencyOfABoundClassThrows(): void
    {
        $container = $this->build([
            'consumer' => singleton(OptionalConsumer::class),
            Gate::class => singleton(GateThatNeedsText::class),
        ]);

        $this->expectExceptionMessage('text');
        $container->get('consumer');
    }

    #[Test]
    public function aNameInjectedIntoAnOptionalParameterWins(): void
    {
        foreach ([singleton(), scoped()] as $way) {
            $container = $this->build([
                NamedConsumer::class => $way,
                Gate::class => singleton(OpenGate::class),
                'gate.strict' => singleton(StrictGate::class),
            ]);
            $consumer = $container->get(NamedConsumer::class);

            self::assertInstanceOf(NamedConsumer::class, $consumer);
            self::assertInstanceOf(StrictGate::class, $consumer->gate);
        }
    }

    #[Test]
    public function aValueSetByHandStillWins(): void
    {
        $mine = new OpenGate();
        $container = $this->build([
            'consumer' => \DI\autowire(OptionalConsumer::class)->constructorParameter('gate', $mine),
            Gate::class => singleton(StrictGate::class),
        ]);

        self::assertSame($mine, $this->consumer($container)->gate);
    }

    #[Test]
    public function aBindingForOneConsumerReachesItsOptionalParameter(): void
    {
        foreach ([singleton(), scoped(), transient(), \DI\autowire()] as $way) {
            $builder = new ContainerBuilder();
            $builder->addDefinitions([OptionalConsumer::class => $way]);
            $builder->when(OptionalConsumer::class)->needs(Gate::class)->provide(StrictGate::class);
            $consumer = $builder->build()->get(OptionalConsumer::class);

            self::assertInstanceOf(OptionalConsumer::class, $consumer);
            self::assertInstanceOf(StrictGate::class, $consumer->gate);
        }
    }

    #[Test]
    public function anEntryPhpDiHoldsThatCannotBeBuiltThrows(): void
    {
        $container = new ContainerBuilder()
            ->configurePHPDI(static function (\DI\ContainerBuilder $builder): void {
                $builder->addDefinitions([Gate::class => \DI\get('gate.nobody.bound')]);
            })
            ->addDefinitions(['consumer' => singleton(OptionalConsumer::class)])
            ->build();

        $this->expectExceptionMessage('gate.nobody.bound');
        $container->get('consumer');
    }

    #[Test]
    public function whatIsBoundIsReadWhenTheObjectIsBuilt(): void
    {
        $container = $this->build([]);
        $before = $container->make(OptionalConsumer::class);
        $container->phpdi()->set(Gate::class, new StrictGate());
        $after = $container->make(OptionalConsumer::class);

        self::assertInstanceOf(OptionalConsumer::class, $before);
        self::assertInstanceOf(OptionalConsumer::class, $after);
        self::assertInstanceOf(OpenGate::class, $before->gate);
        self::assertInstanceOf(StrictGate::class, $after->gate);
    }

    #[Test]
    public function aParameterOfTheClasssOwnTypeIsNeverItself(): void
    {
        $nodes = [
            $this->build([])->get(OptionalNode::class),
            $this->build([])->make(OptionalNode::class),
            $this->build([OptionalNode::class => singleton()])->get(OptionalNode::class),
        ];

        foreach ($nodes as $node) {
            self::assertInstanceOf(OptionalNode::class, $node);
            self::assertNull($node->parent);
        }
    }

    #[Test]
    public function aRequiredParameterStillReceivesAClassThatNeedsAPhpClass(): void
    {
        $consumer = $this->build([])->get(NeedsMoment::class);

        self::assertInstanceOf(NeedsMoment::class, $consumer);
        self::assertInstanceOf(Moment::class, $consumer->moment);
    }

    #[Test]
    public function aSingletonIsRefusedAScopedServiceHoweverItIsBound(): void
    {
        $scoped = [OtherGate::class => scoped(PlainOtherGate::class), 'other.gate' => scoped(PlainOtherGate::class)];

        $ways = [
            singleton(HoldsScoped::class),
            \DI\autowire(HoldsScoped::class),
            singleton(HoldsNamedScoped::class),
            singleton(static function (ContainerInterface $c): Gate {
                $other = optional($c, ['other' => OtherGate::class])['other'] ?? null;

                return new HoldsScoped($other instanceof OtherGate ? $other : null);
            }),
            ['inside' => \DI\autowire(HoldsScoped::class)],
        ];

        foreach ($ways as $way) {
            try {
                $this->build([...$scoped, Gate::class => $way])->get(Gate::class);
                self::fail('A singleton would keep a scoped service.');
            } catch (Exception $e) {
                self::assertStringContainsString('which is scoped', $e->getMessage());
            }
        }

        $made = $this->build($scoped)->make(HoldsScoped::class);
        self::assertInstanceOf(HoldsScoped::class, $made);
        self::assertInstanceOf(PlainOtherGate::class, $made->other);
    }

    #[Test]
    public function aBindingForTheClassReachesItBehindAnInterfaceAndInsideAnotherDefinition(): void
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            'single' => singleton(OptionalConsumer::class),
            'scoped' => scoped(OptionalConsumer::class),
            'nested' => ['consumer' => \DI\autowire(OptionalConsumer::class)],
        ]);
        $builder->when(OptionalConsumer::class)->needs(Gate::class)->provide(StrictGate::class);
        $container = $builder->build();
        $nested = $container->get('nested');
        self::assertIsArray($nested);

        foreach ([$container->get('single'), $container->get('scoped'), $nested['consumer'] ?? null] as $consumer) {
            self::assertInstanceOf(OptionalConsumer::class, $consumer);
            self::assertInstanceOf(StrictGate::class, $consumer->gate);
        }
    }

    #[Test]
    public function aNameNobodyBoundLeavesTheDefault(): void
    {
        foreach ([singleton(), scoped()] as $way) {
            $consumer = $this->build([NamedConsumer::class => $way])->get(NamedConsumer::class);

            self::assertInstanceOf(NamedConsumer::class, $consumer);
            self::assertInstanceOf(OpenGate::class, $consumer->gate);
        }
    }

    #[Test]
    public function makeFollowsTheSameRule(): void
    {
        $consumer = $this->build([Gate::class => singleton(StrictGate::class)])->make(OptionalConsumer::class);

        self::assertInstanceOf(OptionalConsumer::class, $consumer);
        self::assertInstanceOf(StrictGate::class, $consumer->gate);
    }

    #[Test]
    public function autowiringTurnedOffStaysOff(): void
    {
        $container = new ContainerBuilder()
            ->configurePHPDI(static function (\DI\ContainerBuilder $builder): void {
                $builder->useAutowiring(false);
            })
            ->addDefinitions([OptionalConsumer::class => \DI\create()])
            ->build();
        $consumer = $container->get(OptionalConsumer::class);

        self::assertInstanceOf(OptionalConsumer::class, $consumer);
        self::assertInstanceOf(OpenGate::class, $consumer->gate);
        self::assertNull($consumer->strict);
    }

    #[Test]
    public function optionalGivesOnlyTheArgumentsTheContainerProvides(): void
    {
        $container = $this->build([Gate::class => singleton(StrictGate::class)]);

        self::assertSame(
            ['gate' => $container->get(Gate::class)],
            optional($container, ['gate' => Gate::class, 'other' => OtherGate::class]),
        );
    }

    #[Test]
    public function aServiceBoundToTheTypeItWrapsIsRefusedInsteadOfRecursing(): void
    {
        foreach ([scoped(GateAround::class), transient(GateAround::class), singleton(GateAround::class)] as $way) {
            $container = $this->build([Gate::class => $way]);

            try {
                $container->get(Gate::class);
                self::fail('A service that needs itself was built.');
            } catch (\Psr\Container\ContainerExceptionInterface $e) {
                self::assertStringContainsStringIgnoringCase('circular dependency', $e->getMessage());
            }
        }
    }

    #[Test]
    public function aRefusedCircleLeavesNothingBehind(): void
    {
        $state = new class {
            public bool $broken = true;
        };
        $container = $this->build([
            Gate::class => scoped(static fn(ScopedContainer $c): Gate => $state->broken ? new GateAround(self::gate($c)) : new OpenGate()),
        ]);

        try {
            $container->get(Gate::class);
            self::fail('A service that needs itself was built.');
        } catch (ContainerException $e) {
            self::assertStringContainsString(Gate::class . ' -> ' . Gate::class, $e->getMessage());
        }

        $state->broken = false;
        self::assertInstanceOf(OpenGate::class, $container->get(Gate::class));
    }

    private static function gate(ScopedContainer $container): Gate
    {
        $gate = $container->get(Gate::class);
        self::assertInstanceOf(Gate::class, $gate);

        return $gate;
    }

    private function consumer(ScopedContainer $container): OptionalConsumer
    {
        $consumer = $container->get('consumer');
        self::assertInstanceOf(OptionalConsumer::class, $consumer);

        return $consumer;
    }

    /**
     * @param array<string, mixed> $definitions
     */
    private function build(array $definitions): ScopedContainer
    {
        return new ContainerBuilder()->addDefinitions($definitions)->build();
    }
}

interface Gate {}

interface OtherGate {}

final class OpenGate implements Gate {}

final class StrictGate implements Gate {}

final class PlainOtherGate implements OtherGate {}

final class GateThatNeedsText implements Gate
{
    public function __construct(
        public readonly string $text,
    ) {}
}

final class GateAround implements Gate
{
    public function __construct(
        public readonly Gate $inner = new OpenGate(),
    ) {}
}

final class OptionalConsumer
{
    public function __construct(
        public readonly Gate $gate = new OpenGate(),
        public readonly null|Gate $nullable = null,
        public readonly null|StrictGate $strict = null,
        public readonly null|DateTimeImmutable $since = null,
        public readonly null|Closure $callback = null,
        public readonly null|GateThatNeedsText $needsText = null,
        public readonly int $count = 7,
        public readonly OtherGate|GateThatNeedsText|null $either = null,
    ) {}
}

final class NamedConsumer
{
    public function __construct(
        #[Inject('gate.strict')]
        public readonly Gate $gate = new OpenGate(),
    ) {}
}

final class OptionalNode
{
    public function __construct(
        public readonly null|OptionalNode $parent = null,
    ) {}
}

final class Moment
{
    public function __construct(
        public readonly DateTimeImmutable $at,
    ) {}
}

final class NeedsMoment
{
    public function __construct(
        public readonly null|Moment $moment,
    ) {}
}

final class HoldsScoped implements Gate
{
    public function __construct(
        public readonly OtherGate|null $other = null,
    ) {}
}

final class HoldsNamedScoped implements Gate
{
    public function __construct(
        #[Inject('other.gate')]
        public readonly OtherGate|null $other = null,
    ) {}
}
