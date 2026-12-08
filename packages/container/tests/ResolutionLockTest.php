<?php

declare(strict_types=1);

/**
 * Resolution lock contract: a provider that offers the lock guards every first build of a PHP-DI entry, and no more.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Tests;

use Closure;

use function DI\factory;

use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Context\ArrayContext;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;

use function PHPdot\Container\singleton;
use function PHPdot\Container\transient;

use PHPdot\Contracts\Container\ContextInterface;
use PHPdot\Contracts\Container\ContextProviderInterface;
use PHPdot\Contracts\Container\ResolutionLockInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use stdClass;

final class ResolutionLockTest extends TestCase
{
    /**
     * @var list<string> The entries the container asked the lock to guard, in order.
     */
    private array $guarded = [];

    #[Test]
    public function theFirstBuildOfASingletonIsGuardedAndLaterReadsAreNot(): void
    {
        $container = $this->container(['clock' => singleton(static fn(): stdClass => new stdClass())]);

        $first = $container->get('clock');
        $second = $container->get('clock');

        self::assertSame($first, $second);
        self::assertSame(['clock'], $this->guarded);
    }

    #[Test]
    public function aSingletonDependencyIsGuardedUnderItsOwnId(): void
    {
        $container = $this->container([
            'outer' => singleton(static fn(ContainerInterface $c): mixed => $c->get('inner')),
            'inner' => singleton(static fn(): stdClass => new stdClass()),
        ]);

        $container->get('outer');

        self::assertSame(['outer', 'inner'], $this->guarded);
    }

    #[Test]
    public function anAutowiredConstructorDependencyIsGuardedUnderItsOwnId(): void
    {
        $container = $this->container([
            ResolutionLockConsumer::class => singleton(ResolutionLockConsumer::class),
            ResolutionLockDependency::class => singleton(ResolutionLockDependency::class),
        ]);

        $container->get(ResolutionLockConsumer::class);

        self::assertSame([ResolutionLockConsumer::class, ResolutionLockDependency::class], $this->guarded);
    }

    #[Test]
    public function aFailedBuildIsGuardedAgainOnTheNextRead(): void
    {
        $attempts = 0;
        $container = $this->container([
            'flaky' => singleton(static function () use (&$attempts): stdClass {
                $attempts++;

                return $attempts === 1 ? throw new RuntimeException('first build failed') : new stdClass();
            }),
        ]);

        try {
            $container->get('flaky');
            self::fail('The first build must fail.');
        } catch (RuntimeException $failure) {
            self::assertSame('first build failed', $failure->getMessage());
        }

        self::assertInstanceOf(stdClass::class, $container->get('flaky'));
        self::assertSame(['flaky', 'flaky'], $this->guarded);
    }

    #[Test]
    public function everyMakeIsGuarded(): void
    {
        $container = $this->container(['report' => factory(static fn(): stdClass => new stdClass())]);

        $first = $container->make('report');
        $second = $container->make('report');

        self::assertNotSame($first, $second);
        self::assertSame(['report', 'report'], $this->guarded);
    }

    #[Test]
    public function scopedAndTransientEntriesNeverTouchTheLock(): void
    {
        $container = $this->container([
            'request' => scoped(static fn(): stdClass => new stdClass()),
            'message' => transient(static fn(): stdClass => new stdClass()),
        ]);

        $container->get('request');
        $container->get('message');
        $container->make('request');
        $container->make('message');

        self::assertSame([], $this->guarded);
    }

    #[Test]
    public function aProviderWithoutTheLockResolvesAsBefore(): void
    {
        $container = new ContainerBuilder()
            ->addDefinitions(['clock' => singleton(static fn(): stdClass => new stdClass())])
            ->build();

        self::assertSame($container->get('clock'), $container->get('clock'));
        self::assertSame([], $this->guarded);
    }

    /**
     * @param array<string, mixed> $definitions
     */
    private function container(array $definitions): ScopedContainer
    {
        $record = function (string $id): void {
            $this->guarded[] = $id;
        };

        $provider = new class ($record) implements ContextProviderInterface, ResolutionLockInterface {
            private readonly ArrayContext $context;

            /**
             * @param Closure(string): void $record
             */
            public function __construct(
                private readonly Closure $record,
            ) {
                $this->context = new ArrayContext();
            }

            public function getContext(): ContextInterface
            {
                return $this->context;
            }

            public function exclusive(string $id, Closure $build): mixed
            {
                ($this->record)($id);

                return $build();
            }
        };

        return new ContainerBuilder()->withContextProvider($provider)->addDefinitions($definitions)->build();
    }
}

final class ResolutionLockDependency {}

final readonly class ResolutionLockConsumer
{
    public function __construct(
        public ResolutionLockDependency $dependency,
    ) {}
}
