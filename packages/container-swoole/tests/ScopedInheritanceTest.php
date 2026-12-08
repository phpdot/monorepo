<?php

declare(strict_types=1);

/**
 * Scoped inheritance: a child coroutine reads an entry marked inherit from its nearest living ancestor, and no other.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Swoole\Tests;

use Closure;
use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;
use PHPdot\Container\Swoole\SwooleContextProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

final class ScopedInheritanceTest extends TestCase
{
    #[Test]
    public function aChildReadsTheInheritedEntryItsParentHolds(): void
    {
        $seen = $this->inRequest(function (ScopedContainer $container): array {
            $parent = $container->get('holder');

            return [$parent, $this->inChild(static fn(): mixed => $container->get('holder'))];
        });

        self::assertSame($seen[0], $seen[1]);
    }

    #[Test]
    public function aGrandchildReadsItThroughAParentThatNeverAsked(): void
    {
        $seen = $this->inRequest(function (ScopedContainer $container): array {
            $top = $container->get('holder');
            $grandchild = $this->inChild(fn(): mixed => $this->inChild(
                static fn(): mixed => $container->get('holder'),
            ));

            return [$top, $grandchild];
        });

        self::assertSame($seen[0], $seen[1]);
    }

    #[Test]
    public function anEntryNotMarkedInheritStaysPrivateToEachCoroutine(): void
    {
        $seen = $this->inRequest(function (ScopedContainer $container): array {
            $parent = $container->get('connection');

            return [$parent, $this->inChild(static fn(): mixed => $container->get('connection'))];
        });

        self::assertInstanceOf(stdClass::class, $seen[1]);
        self::assertNotSame($seen[0], $seen[1]);
    }

    #[Test]
    public function whatAChildBuildsFirstDoesNotReachItsParent(): void
    {
        $seen = $this->inRequest(function (ScopedContainer $container): array {
            $child = $this->inChild(static fn(): mixed => $container->get('holder'));

            return [$child, $container->get('holder')];
        });

        self::assertInstanceOf(stdClass::class, $seen[0]);
        self::assertNotSame($seen[0], $seen[1]);
    }

    #[Test]
    public function aChildWhoseParentHasEndedBuildsItsOwn(): void
    {
        $container = $this->container();
        $seen = [];

        Coroutine\run(static function () use ($container, &$seen): void {
            $late = new Channel(1);

            Coroutine::create(static function () use ($container, &$seen, $late): void {
                $seen[] = $container->get('holder');

                Coroutine::create(static function () use ($container, $late): void {
                    Coroutine::sleep(0.02);
                    $late->push($container->get('holder'));
                });
            });

            $seen[] = $late->pop(2.0);
        });

        self::assertInstanceOf(stdClass::class, $seen[1]);
        self::assertNotSame($seen[0], $seen[1]);
    }

    #[Test]
    public function aParentThatHasEndedHidesALivingGrandparent(): void
    {
        $container = $this->container();
        $seen = [];

        Coroutine\run(static function () use ($container, &$seen): void {
            $seen[] = $container->get('holder');
            $late = new Channel(1);

            Coroutine::create(static function () use ($container, $late): void {
                Coroutine::create(static function () use ($container, $late): void {
                    Coroutine::sleep(0.02);
                    $late->push($container->get('holder'));
                });
            });

            $seen[] = $late->pop(2.0);
        });

        self::assertInstanceOf(stdClass::class, $seen[1]);
        self::assertNotSame($seen[0], $seen[1]);
    }

    #[Test]
    public function aChildKeepsWhatItInheritedAfterItsParentEnds(): void
    {
        $container = $this->container();
        $seen = [];

        Coroutine\run(static function () use ($container, &$seen): void {
            $late = new Channel(1);

            Coroutine::create(static function () use ($container, &$seen, $late): void {
                $seen[] = $container->get('holder');

                Coroutine::create(static function () use ($container, $late): void {
                    $early = $container->get('holder');
                    Coroutine::sleep(0.02);
                    $late->push([$early, $container->get('holder')]);
                });
            });

            $seen[] = $late->pop(2.0);
        });

        self::assertSame([$seen[0], $seen[0]], $seen[1]);
    }

    #[Test]
    public function twoRequestsNeverShareAnInheritedEntry(): void
    {
        $container = $this->container();
        $seen = [];

        Coroutine\run(function () use ($container, &$seen): void {
            foreach ([0, 1] as $request) {
                Coroutine::create(function () use ($container, &$seen, $request): void {
                    $container->get('holder');
                    $seen[$request] = $this->inChild(static fn(): mixed => $container->get('holder'));
                });
            }
        });

        self::assertInstanceOf(stdClass::class, $seen[0]);
        self::assertInstanceOf(stdClass::class, $seen[1]);
        self::assertNotSame($seen[0], $seen[1]);
    }

    #[Test]
    public function outsideACoroutineAnInheritedEntryResolvesAsAnyScopedEntry(): void
    {
        $container = $this->container();

        self::assertSame($container->get('holder'), $container->get('holder'));
    }

    private function container(): ScopedContainer
    {
        return new ContainerBuilder()
            ->withContextProvider(new SwooleContextProvider())
            ->addDefinitions([
                'holder' => scoped(static fn(): stdClass => new stdClass(), inherit: true),
                'connection' => scoped(static fn(): stdClass => new stdClass()),
            ])
            ->build();
    }

    /**
     * Runs the body in one top-level coroutine, as a request would run, and returns what it returned.
     *
     * @param Closure(ScopedContainer): array<int, mixed> $body
     *
     * @return array<int, mixed>
     */
    private function inRequest(Closure $body): array
    {
        $container = $this->container();
        $seen = [];

        Coroutine\run(static function () use ($body, $container, &$seen): void {
            $seen = $body($container);
        });

        return $seen;
    }

    /**
     * Runs the task in a child of the current coroutine and returns its value once the child has finished.
     *
     * @param Closure(): mixed $task
     */
    private function inChild(Closure $task): mixed
    {
        $done = new Channel(1);

        Coroutine::create(static function () use ($task, $done): void {
            $done->push($task());
        });

        return $done->pop(2.0);
    }
}
