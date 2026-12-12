<?php

declare(strict_types=1);

/**
 * The last definition of an id replaces every earlier one, whatever their lifetimes.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Tests;

use ArrayObject;
use Closure;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Context\ArrayContext;
use PHPdot\Container\Context\CallbackContextProvider;
use PHPdot\Container\ContextResetter;
use PHPdot\Container\Exception\ContainerException;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;

use function PHPdot\Container\singleton;
use function PHPdot\Container\transient;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OverrideTest extends TestCase
{
    private ArrayContext $context;

    protected function setUp(): void
    {
        $this->context = new ArrayContext();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function everyPair(): iterable
    {
        foreach (['singleton', 'scoped', 'transient', 'raw'] as $package) {
            foreach (['singleton', 'scoped', 'transient', 'raw'] as $app) {
                yield "{$app} over {$package}" => [$package, $app];
            }
        }
    }

    #[Test]
    #[DataProvider('everyPair')]
    public function theApplicationsDefinitionWins(string $package, string $app): void
    {
        $container = $this->builder()
            ->addDefinitions(['s' => self::as($package, 'package')])
            ->addDefinitions(['s' => self::as($app, 'app')])
            ->build();

        $this->assertIsTheApps($container, $app);
    }

    #[Test]
    #[DataProvider('everyPair')]
    public function theLastRegistrationOnABuiltContainerWins(string $package, string $app): void
    {
        $container = $this->builder()->addDefinitions(['s' => self::as($package, 'package')])->build();
        $make = static fn(): ArrayObject => new ArrayObject(['app']);

        if ($app === 'scoped') {
            $container->registerScoped('s', $make);
        } elseif ($app === 'transient') {
            $container->registerTransient('s', $make);
        } else {
            $container->phpdi()->set('s', $make);
            $container->registerPhpDiId('s');
        }

        $this->assertIsTheApps($container, $app);
    }

    #[Test]
    public function whatIsGivenToPhpDisBuilderWinsToo(): void
    {
        foreach (['singleton', 'scoped', 'transient', 'raw'] as $package) {
            $container = $this->builder()
                ->addDefinitions(['s' => self::as($package, 'package')])
                ->configurePHPDI(static function (\DI\ContainerBuilder $builder): void {
                    $builder->addDefinitions(['s' => \DI\factory(self::making('app'))]);
                })
                ->build();

            $this->assertIsTheApps($container, 'raw');
        }
    }

    #[Test]
    public function theDestroyCallbackOfAReplacedEntryIsGone(): void
    {
        $ended = 0;
        $container = new ContainerBuilder()
            ->addDefinitions(['s' => scoped(self::making('package'), onDestroy: static function () use (&$ended): void {
                $ended++;
            })])
            ->addDefinitions(['s' => scoped(self::making('app'))])
            ->build();
        $container->get('s');
        $resetter = $container->get(ContextResetter::class);
        self::assertInstanceOf(ContextResetter::class, $resetter);
        $resetter->reset();

        self::assertSame(0, $ended);
    }

    #[Test]
    public function aSingletonMayNeedAnEntryTheApplicationMadeASingleton(): void
    {
        $container = $this->builder()
            ->addDefinitions([Person::class => scoped(Ada::class), NeedsPerson::class => singleton()])
            ->addDefinitions([Person::class => singleton(Grace::class)])
            ->build();

        $holder = $container->get(NeedsPerson::class);
        self::assertInstanceOf(NeedsPerson::class, $holder);
        self::assertInstanceOf(Grace::class, $holder->person);
    }

    #[Test]
    public function aWildcardMayNameAnArgument(): void
    {
        $definition = [__NAMESPACE__ . '\\*Service' => \DI\autowire()->constructorParameter('text', 'given')];

        $configured = $this->builder()->configurePHPDI(static function (\DI\ContainerBuilder $builder) use ($definition): void {
            $builder->addDefinitions($definition);
        });

        foreach ([$this->builder()->addDefinitions($definition), $configured] as $builder) {
            $service = $builder->build()->phpdi()->get(TextService::class);
            self::assertInstanceOf(TextService::class, $service);
            self::assertSame('given', $service->text);
        }
    }

    #[Test]
    public function aBrokenDefinitionThatWasReplacedBreaksNothing(): void
    {
        foreach (['singleton', 'scoped', 'transient', 'raw'] as $app) {
            $container = $this->builder()
                ->addDefinitions(['s' => \DI\autowire('Not\Installed')->constructorParameter('dsn', 'x')])
                ->addDefinitions(['s' => self::as($app, 'app')])
                ->build();

            $this->assertIsTheApps($container, $app);
        }
    }

    #[Test]
    public function aFullDefinitionMayBeDecoratedAfterIt(): void
    {
        $decorated = \DI\decorate(static fn(mixed $s): ArrayObject => new ArrayObject([$s]));
        $scoped = $this->builder()->addDefinitions(['s' => scoped(self::making('package'))]);
        $container = $scoped->configurePHPDI(static function (\DI\ContainerBuilder $builder) use ($decorated): void {
            $builder->addDefinitions(['s' => \DI\factory(self::making('app'))]);
            $builder->addDefinitions(['s' => $decorated]);
        })->build();

        $entry = $container->get('s');
        self::assertInstanceOf(ArrayObject::class, $entry);
        self::assertInstanceOf(ArrayObject::class, $entry[0]);
    }

    #[Test]
    public function decoratingAScopedEntryIsRefusedInsteadOfIgnored(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage("Cannot extend 's'");

        $this->builder()
            ->addDefinitions(['s' => scoped(self::making('package'))])
            ->addDefinitions(['s' => \DI\decorate(static fn(object $s): object => $s)])
            ->build();
    }

    #[Test]
    public function theApplicationMayReplaceADecoratedScopedEntry(): void
    {
        foreach (['singleton', 'scoped', 'transient', 'raw'] as $app) {
            $container = $this->builder()
                ->addDefinitions(['s' => scoped(self::making('package'))])
                ->addDefinitions(['s' => \DI\decorate(static fn(object $s): object => $s)])
                ->addDefinitions(['s' => self::as($app, 'app')])
                ->build();

            $this->assertIsTheApps($container, $app);
        }
    }

    #[Test]
    public function addingToAScopedEntryIsRefusedToo(): void
    {
        $this->expectException(ContainerException::class);

        $this->builder()
            ->addDefinitions(['s' => scoped(self::making('package'))])
            ->addDefinitions(['s' => \DI\add(['more'])])
            ->build();
    }

    private static function as(string $lifetime, string $from): mixed
    {
        return match ($lifetime) {
            'singleton' => singleton(self::making($from)),
            'scoped' => scoped(self::making($from)),
            'transient' => transient(self::making($from)),
            default => \DI\factory(self::making($from)),
        };
    }

    /**
     * @return Closure(): ArrayObject<int, string>
     */
    private static function making(string $from): Closure
    {
        return static fn(): ArrayObject => new ArrayObject([$from]);
    }

    private function builder(): ContainerBuilder
    {
        return new ContainerBuilder()->withContextProvider(new CallbackContextProvider(fn(): ArrayContext => $this->context));
    }

    private function assertIsTheApps(ScopedContainer $container, string $lifetime): void
    {
        $first = $container->get('s');
        self::assertInstanceOf(ArrayObject::class, $first);
        self::assertSame(['app'], $first->getArrayCopy());
        self::assertSame($lifetime !== 'transient', $first === $container->get('s'));

        $this->context = new ArrayContext();

        self::assertSame(in_array($lifetime, ['singleton', 'raw'], true), $first === $container->get('s'));
        self::assertSame($lifetime === 'raw' ? 'SINGLETON' : strtoupper($lifetime), $container->describe('s')['scope']);
    }
}

final class TextService
{
    public function __construct(
        public readonly string $text,
    ) {}
}
