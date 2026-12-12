<?php

declare(strict_types=1);

/**
 * A singleton never receives a scoped service, by any path.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Tests;

use Closure;
use PHPdot\Container\Attribute\Inject;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Context\ArrayContext;
use PHPdot\Container\Context\CallbackContextProvider;
use PHPdot\Container\Definition\ScopedDefinition;
use PHPdot\Container\Exception\ContainerException;

use function PHPdot\Container\optional;

use PHPdot\Container\Scope;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;

use function PHPdot\Container\singleton;
use function PHPdot\Container\transient;

use PHPdot\Container\Validation\ScopeMismatchException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

final class SingletonScopeTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function keptFromTheStart(): iterable
    {
        yield 'a required parameter' => [['s' => singleton(NeedsPerson::class)]];
        yield 'an optional parameter' => [['s' => singleton(MayHavePerson::class)]];
        yield 'a name' => [['s' => singleton(NeedsNamedPerson::class), 'person' => scoped(Ada::class)]];
        yield 'a union' => [['s' => singleton(NeedsEither::class)]];
        yield 'a class nobody registered' => [['s' => singleton(NeedsHelper::class)]];
        yield 'a class nobody registered, further down' => [['s' => singleton(NeedsDeepHelper::class)]];
        yield 'a transient behind an interface' => [['s' => singleton(NeedsMiddle::class), Middle::class => transient(PersonalMiddle::class)]];
        yield 'a raw autowired definition' => [['s' => \DI\autowire(NeedsPerson::class)]];
        yield 'a lazy definition' => [['s' => \DI\autowire(MayHavePerson::class)->lazy()]];
        yield 'a created object' => [['s' => \DI\create(NeedsPerson::class)->constructor(\DI\get(Person::class))]];
        yield 'an alias' => [['s' => \DI\get(Person::class)]];
        yield 'a list' => [['s' => [\DI\autowire(MayHavePerson::class)]]];
        yield 'a definition inside another' => [['s' => \DI\create(Holder::class)->constructor(\DI\autowire(MayHavePerson::class))]];
        yield 'a wildcard' => [['s.*' => \DI\autowire(MayHavePerson::class)]];
        yield 'a decorated entry' => [['s' => \DI\decorate(static fn(object $s): object => $s), 'person' => scoped(Ada::class)]];
        yield 'a factory that calls the constructor' => [[NeedsHelper::class => new ScopedDefinition(
            Scope::SINGLETON,
            factory: static fn(ContainerInterface $c): object => new NeedsHelper(self::helper($c)),
            constructs: true,
        )]];
    }

    /**
     * @param array<string, mixed> $definitions
     */
    #[Test]
    #[DataProvider('keptFromTheStart')]
    public function isRefusedWhenTheContainerIsBuilt(array $definitions): void
    {
        $builder = new ContainerBuilder()->addDefinitions([Person::class => scoped(Ada::class)]);

        if (array_key_exists('s', $definitions) && $definitions['s'] instanceof \DI\Definition\Helper\FactoryDefinitionHelper) {
            $builder->addDefinitions(['s' => \DI\autowire(MayHavePerson::class)]);
        }

        $this->expectException(ScopeMismatchException::class);
        $this->expectExceptionMessage('which is scoped');

        $builder->addDefinitions($definitions)->build();
    }

    #[Test]
    public function isRefusedWhenItsOwnBindingIsScoped(): void
    {
        $builder = new ContainerBuilder()->addDefinitions([
            's' => singleton(NeedsPerson::class),
            Person::class => singleton(Grace::class),
            Ada::class => scoped(),
        ]);
        $builder->when(NeedsPerson::class)->needs(Person::class)->provide(Ada::class);

        $this->expectException(ScopeMismatchException::class);

        $builder->build();
    }

    #[Test]
    public function theMessageNamesTheWay(): void
    {
        $this->expectExceptionMessage('depends on "' . Person::class . '" which is scoped, through ' . DeepHelper::class . ' -> ' . Helper::class);

        new ContainerBuilder()->addDefinitions([Person::class => scoped(Ada::class), 's' => singleton(NeedsDeepHelper::class)])->build();
    }

    /**
     * @return iterable<string, array{Closure(ContainerInterface): mixed}>
     */
    public static function takenByAFactory(): iterable
    {
        yield 'get' => [static fn(ContainerInterface $c): mixed => $c->get(Person::class)];
        yield 'optional' => [static fn(ContainerInterface $c): object => (object) optional($c, ['person' => Person::class])];
        yield 'make' => [static fn(ContainerInterface $c): mixed => self::ours($c)->make(Person::class)];
        yield 'make a class' => [static fn(ContainerInterface $c): mixed => self::ours($c)->make(MayHavePerson::class)];
        yield 'a class nobody registered' => [static fn(ContainerInterface $c): mixed => $c->get(Helper::class)];
        yield 'a transient' => [static fn(ContainerInterface $c): mixed => $c->get(Middle::class)];
        yield 'a transient with a factory' => [static fn(ContainerInterface $c): mixed => $c->get('middle')];
        yield 'a call' => [static fn(ContainerInterface $c): mixed => self::ours($c)->call([Helper::class, 'person'])];
    }

    /**
     * @param Closure(ContainerInterface): mixed $factory
     */
    #[Test]
    #[DataProvider('takenByAFactory')]
    public function isRefusedWhenItsFactoryAsks(Closure $factory): void
    {
        foreach ([singleton($factory), \DI\factory($factory)] as $definition) {
            $container = $this->build([
                's' => $definition,
                Middle::class => transient(PersonalMiddle::class),
                'middle' => transient(static fn(ContainerInterface $c): object => (object) [$c->get(Person::class)]),
            ]);
            $container->get(Helper::class);

            $this->assertRefused($container, 's');
            self::assertInstanceOf(Ada::class, $container->get(Person::class));
            self::assertInstanceOf(Helper::class, $container->get(Helper::class));
        }
    }

    #[Test]
    public function aBindingWrittenAsAFactoryIsWatchedToo(): void
    {
        foreach ([\DI\autowire(MayHavePerson::class), \DI\autowire(MayHavePerson::class)->lazy()] as $definition) {
            $builder = new ContainerBuilder()->addDefinitions(['person' => scoped(Ada::class), 's' => $definition]);
            $builder->when(MayHavePerson::class)->needs(Person::class)->provide(static fn(ContainerInterface $c): mixed => $c->get('person'));

            $this->assertRefused($builder->build(), 's', static fn(mixed $s): mixed => $s instanceof MayHavePerson ? $s->person : null);
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function lazyWithAFactoryInside(): iterable
    {
        $person = \DI\factory(static fn(ContainerInterface $c): mixed => $c->get(Person::class));

        yield 'autowired' => [\DI\autowire(MayHavePerson::class)->lazy()->constructorParameter('person', $person)];
        yield 'created' => [\DI\create(MayHavePerson::class)->lazy()->constructor($person)];
    }

    #[Test]
    #[DataProvider('lazyWithAFactoryInside')]
    public function aLazyObjectFilledLaterIsWatchedToo(mixed $definition): void
    {
        $use = static fn(mixed $s): mixed => $s instanceof MayHavePerson ? $s->person : null;

        $this->assertRefused($this->build(['s' => $definition]), 's', $use);

        $container = $this->build(['s' => $definition]);
        $this->assertRefused($container, 's', static fn(mixed $s): mixed => $container->make(Touches::class, ['touch' => static fn(): mixed => $use($s)]));
    }

    #[Test]
    public function makeIsJudgedByWhatItIsNotGiven(): void
    {
        $container = $this->build([
            's' => singleton(static fn(ContainerInterface $c): mixed => self::ours($c)->make(NeedsPerson::class, ['person' => new Grace()])),
        ]);

        $made = $container->get('s');
        self::assertInstanceOf(NeedsPerson::class, $made);
        self::assertInstanceOf(Grace::class, $made->person);
    }

    #[Test]
    public function makeIsJudgedByPhpDisAttributesWhenTheyAreRead(): void
    {
        $container = new ContainerBuilder()
            ->configurePHPDI(static function (\DI\ContainerBuilder $builder): void {
                $builder->useAttributes(true);
            })
            ->addDefinitions([
                Person::class => scoped(Ada::class),
                'grace' => singleton(Grace::class),
                's' => singleton(static fn(ContainerInterface $c): mixed => self::ours($c)->make(NeedsGrace::class)),
            ])->build();

        $made = $container->get('s');
        self::assertInstanceOf(NeedsGrace::class, $made);
        self::assertInstanceOf(Grace::class, $made->person);
    }

    #[Test]
    public function judgingAMakeChangesNothing(): void
    {
        $container = $this->build([
            's' => singleton(static fn(ContainerInterface $c): mixed => self::ours($c)->make(Holder::class, ['held' => new Ada()])),
        ]);
        $container->phpdi()->set(Holder::class, \DI\create(Holder::class)->constructor(\DI\create(Grace::class)));

        self::assertInstanceOf(Holder::class, $container->get('s'));
        $made = $container->make(Holder::class);
        self::assertInstanceOf(Holder::class, $made);
        self::assertInstanceOf(Grace::class, $made->held);
    }

    #[Test]
    public function aDecoratedConstructorIsStillJudgedByBuild(): void
    {
        $this->expectException(ScopeMismatchException::class);

        new ContainerBuilder()
            ->addDefinitions([Person::class => scoped(Ada::class), NeedsHelper::class => new ScopedDefinition(
                Scope::SINGLETON,
                factory: static fn(ContainerInterface $c): NeedsHelper => new NeedsHelper(self::helper($c)),
                constructs: true,
            )])
            ->addDefinitions([NeedsHelper::class => \DI\decorate(static fn(object $helper): object => $helper)])
            ->build();
    }

    #[Test]
    public function aReplacedDefinitionIsNotJudged(): void
    {
        $harmless = \DI\autowire(NeedsPerson::class)->constructorParameter('person', \DI\create(Grace::class));
        $constructs = new ScopedDefinition(
            Scope::SINGLETON,
            factory: static fn(ContainerInterface $c): NeedsHelper => new NeedsHelper(self::helper($c)),
            constructs: true,
        );

        $container = new ContainerBuilder()
            ->addDefinitions([Person::class => scoped(Ada::class), NeedsPerson::class => singleton(), 's' => $constructs])
            ->addDefinitions([NeedsPerson::class => $harmless])
            ->configurePHPDI(static function (\DI\ContainerBuilder $builder): void {
                $builder->addDefinitions(['s' => \DI\create(Grace::class)]);
            })
            ->build();

        self::assertInstanceOf(NeedsPerson::class, $container->get(NeedsPerson::class));
        self::assertInstanceOf(Grace::class, $container->get('s'));
    }

    #[Test]
    public function phpDisOwnMakeKeepsNothingEither(): void
    {
        $made = $this->build([])->phpdi()->make(NeedsPerson::class);

        self::assertInstanceOf(NeedsPerson::class, $made);
        self::assertInstanceOf(Ada::class, $made->person);
    }

    #[Test]
    public function aSingletonWithItsOwnHarmlessBindingIsAllowed(): void
    {
        $builder = new ContainerBuilder()->addDefinitions([Person::class => scoped(Ada::class), NeedsPerson::class => singleton()]);
        $builder->when(NeedsPerson::class)->needs(Person::class)->provide(static fn(): Person => new Grace());
        $holder = $builder->build()->get(NeedsPerson::class);

        self::assertInstanceOf(NeedsPerson::class, $holder);
        self::assertInstanceOf(Grace::class, $holder->person);
    }

    #[Test]
    public function aWildcardLeavesAClassThatExistsAlone(): void
    {
        $container = $this->build([__NAMESPACE__ . '\\*Middle' => \DI\create(__NAMESPACE__ . '\\No*Middle')]);

        self::assertInstanceOf(PlainMiddle::class, $container->get(PlainMiddle::class));
    }

    #[Test]
    public function aScopedEntryRegisteredLaterIsRefusedAsWell(): void
    {
        $container = new ContainerBuilder()->addDefinitions(['s' => singleton(MayHavePerson::class)])->build();
        $container->registerScoped(Person::class, implementation: Ada::class);

        $this->assertRefused($container, 's');
    }

    #[Test]
    public function whatHoldsNothingScopedIsAllowed(): void
    {
        $container = $this->build([
            's' => singleton(NeedsMiddle::class),
            Middle::class => transient(PlainMiddle::class),
            'container' => singleton(KeepsTheContainer::class),
            'by hand' => singleton(static fn(): NeedsPerson => new NeedsPerson(new Grace())),
        ]);

        self::assertInstanceOf(NeedsMiddle::class, $container->get('s'));
        $keeper = $container->get('container');
        self::assertInstanceOf(KeepsTheContainer::class, $keeper);
        self::assertInstanceOf(Ada::class, $keeper->container->get(Person::class));
        self::assertInstanceOf(NeedsPerson::class, $container->get('by hand'));
    }

    #[Test]
    public function aSingletonNeededByAScopedEntryIsItsOwn(): void
    {
        $container = $this->build([
            Middle::class => singleton(static fn(ContainerInterface $c): Middle => new PlainMiddle()),
            's' => scoped(static fn(ContainerInterface $c): object => (object) [$c->get(Middle::class), $c->get(Person::class)]),
        ]);

        self::assertIsObject($container->get('s'));
    }

    #[Test]
    public function makeGivesAnObjectTheContainerDoesNotKeep(): void
    {
        $container = $this->build([]);
        $made = $container->make(MayHavePerson::class);

        self::assertInstanceOf(MayHavePerson::class, $made);
        self::assertInstanceOf(Ada::class, $made->person);
    }

    #[Test]
    public function aCallTakesItsObjectInItsOwnScope(): void
    {
        $context = new ArrayContext();
        $provider = new CallbackContextProvider(static function () use (&$context): ArrayContext {
            return $context;
        });
        $container = new ContainerBuilder()->withContextProvider($provider)->addDefinitions([
            Person::class => scoped(Ada::class),
            'helper' => scoped(Helper::class),
        ])->build();

        foreach ([[Helper::class, 'person'], Helper::class . '::person', ['helper', 'person']] as $callable) {
            $first = $container->call($callable);
            self::assertSame($container->get(Person::class), $first);
            $context = new ArrayContext();
            self::assertNotSame($first, $container->call($callable));
        }
    }

    #[Test]
    public function withoutTheCheckNothingIsRefused(): void
    {
        $container = new ContainerBuilder()->withScopeValidation(false)->addDefinitions([
            Person::class => scoped(Ada::class),
            's' => singleton(MayHavePerson::class),
            'f' => singleton(static fn(ContainerInterface $c): mixed => $c->get(Person::class)),
        ])->build();

        self::assertInstanceOf(MayHavePerson::class, $container->get('s'));
        self::assertInstanceOf(Ada::class, $container->get('f'));
    }

    #[Test]
    public function aSingletonIsBuiltWhereNoContextExists(): void
    {
        $container = new ContainerBuilder()
            ->withContextProvider(new CallbackContextProvider(static fn(): never => throw new RuntimeException('No request.')))
            ->addDefinitions(['s' => singleton(MayHavePerson::class), 'f' => singleton(static fn(): PlainMiddle => new PlainMiddle())])
            ->build();

        self::assertInstanceOf(MayHavePerson::class, $container->get('s'));
        self::assertInstanceOf(PlainMiddle::class, $container->get('f'));
    }

    #[Test]
    public function aWildcardBindsAndItsFailureIsThrown(): void
    {
        $container = new ContainerBuilder()->addDefinitions([
            __NAMESPACE__ . '\\Pers*' => \DI\create(__NAMESPACE__ . '\\NoSuch*'),
            's' => scoped(MayHavePerson::class),
        ])->build();

        $this->expectException(Throwable::class);

        $container->get('s');
    }

    #[Test]
    public function aClassWhoseNamedDependencyNobodyBoundIsNotAutowired(): void
    {
        $holder = new ContainerBuilder()->build()->get(MayHaveNamed::class);

        self::assertInstanceOf(MayHaveNamed::class, $holder);
        self::assertNull($holder->named);
    }

    #[Test]
    public function aFactoryMayAskForItselfAndStop(): void
    {
        $depth = 0;
        $container = new ContainerBuilder()->addDefinitions([
            'tree' => transient(static function (ContainerInterface $c) use (&$depth): object {
                return ++$depth < 3 ? (object) [$c->get('tree')] : (object) [];
            }),
            'endless' => transient(static fn(ContainerInterface $c): mixed => $c->get('endless')),
        ])->build();

        self::assertIsObject($container->get('tree'));
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency: endless -> endless.');

        $container->get('endless');
    }

    private static function ours(ContainerInterface $container): ScopedContainer
    {
        self::assertInstanceOf(ScopedContainer::class, $container);

        return $container;
    }

    private static function helper(ContainerInterface $container): Helper
    {
        $helper = $container->get(Helper::class);
        self::assertInstanceOf(Helper::class, $helper);

        return $helper;
    }

    /**
     * @param Closure(mixed): mixed|null $use
     */
    private function assertRefused(ScopedContainer $container, string $id, Closure|null $use = null): void
    {
        $message = 'Nothing was refused.';

        try {
            $entry = $container->get($id);
            $use === null ? null : $use($entry);
        } catch (Throwable $e) {
            $message = $e->getMessage();
        }

        self::assertStringContainsString('which is scoped', $message);
    }

    /**
     * @param array<string, mixed> $definitions
     */
    private function build(array $definitions): ScopedContainer
    {
        return new ContainerBuilder()->addDefinitions([Person::class => scoped(Ada::class), ...$definitions])->build();
    }
}

interface Person {}

interface Middle {}

final class Ada implements Person {}

final class Grace implements Person {}

final class PlainMiddle implements Middle {}

final class PersonalMiddle implements Middle
{
    public function __construct(
        public readonly Person $person,
    ) {}
}

final class NeedsPerson
{
    public function __construct(
        public readonly Person $person,
    ) {}
}

final class MayHavePerson
{
    public function __construct(
        public readonly Person|null $person = null,
    ) {}
}

final class NeedsGrace
{
    public function __construct(
        #[\DI\Attribute\Inject('grace')]
        public readonly Person $person,
    ) {}
}

final class NeedsNamedPerson
{
    public function __construct(
        #[Inject('person')]
        public readonly object $person,
    ) {}
}

final class MayHaveNamed
{
    public function __construct(
        public readonly NeedsNamedPerson|null $named = null,
    ) {}
}

final class NeedsEither
{
    public function __construct(
        public readonly Middle|Person $either,
    ) {}
}

final class NeedsMiddle
{
    public function __construct(
        public readonly Middle $middle,
    ) {}
}

final class Helper
{
    public function __construct(
        private readonly Person $person,
    ) {}

    public function person(): Person
    {
        return $this->person;
    }
}

final class DeepHelper
{
    public function __construct(
        public readonly Helper $helper,
    ) {}
}

final class NeedsHelper
{
    public function __construct(
        public readonly Helper $helper,
    ) {}
}

final class NeedsDeepHelper
{
    public function __construct(
        public readonly DeepHelper $helper,
    ) {}
}

final class Touches
{
    public function __construct(Closure $touch)
    {
        $touch();
    }
}

final class Holder
{
    public function __construct(
        public readonly object $held,
    ) {}
}

final class KeepsTheContainer
{
    public function __construct(
        public readonly ContainerInterface $container,
    ) {}
}
