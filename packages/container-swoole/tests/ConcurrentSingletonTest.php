<?php

declare(strict_types=1);

/**
 * Concurrent singleton resolution: coroutines asking for one id wait for its first build instead of reading a cycle.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Swoole\Tests;

use ArrayObject;
use Closure;
use DI\DependencyException;

use function DI\factory;

use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Exception\ContainerException;
use PHPdot\Container\ScopedContainer;

use function PHPdot\Container\singleton;

use PHPdot\Container\Swoole\SwooleContextProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use stdClass;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Throwable;

final class ConcurrentSingletonTest extends TestCase
{
    #[Test]
    public function concurrentCallersShareOneBuild(): void
    {
        $builds = 0;
        $container = $this->container([
            'dispatcher' => singleton(static function () use (&$builds): stdClass {
                $builds++;
                Coroutine::sleep(0.02);

                return new stdClass();
            }),
        ]);

        $results = $this->concurrently(array_fill(0, 5, static fn(): mixed => $container->get('dispatcher')));

        self::assertSame(1, $builds);
        self::assertCount(5, $results);
        foreach ($results as $result) {
            self::assertSame($results[0], $result);
        }
    }

    #[Test]
    public function aSingletonNeededByTwoConcurrentBuildsIsBuiltOnce(): void
    {
        $builds = 0;
        $shared = static function () use (&$builds): stdClass {
            $builds++;
            Coroutine::sleep(0.02);

            return new stdClass();
        };
        $needsShared = static function (ContainerInterface $c): stdClass {
            $service = new stdClass();
            $service->shared = $c->get('shared');

            return $service;
        };
        $container = $this->container([
            'shared' => singleton($shared),
            'left' => singleton($needsShared),
            'right' => singleton($needsShared),
        ]);

        [$left, $right] = $this->concurrently([
            static fn(): mixed => $container->get('left'),
            static fn(): mixed => $container->get('right'),
        ]);

        self::assertSame(1, $builds);
        self::assertInstanceOf(stdClass::class, $left);
        self::assertInstanceOf(stdClass::class, $right);
        self::assertSame($left->shared, $right->shared);
    }

    #[Test]
    public function differentSingletonsBuildSideBySide(): void
    {
        $log = new ArrayObject();
        $slow = static fn(string $name, float $seconds): Closure => static function () use ($name, $seconds, $log): stdClass {
            $log->append("{$name} started");
            Coroutine::sleep($seconds);
            $log->append("{$name} finished");

            return new stdClass();
        };
        $container = $this->container([
            'first' => singleton($slow('first', 0.02)),
            'second' => singleton($slow('second', 0.06)),
        ]);

        $this->concurrently([
            static fn(): mixed => $container->get('first'),
            static fn(): mixed => $container->get('second'),
        ]);

        self::assertSame(
            ['first started', 'second started', 'first finished', 'second finished'],
            $log->getArrayCopy(),
        );
    }

    #[Test]
    public function aFailedBuildLeavesTheWaitersToBuildForThemselves(): void
    {
        $attempts = 0;
        $container = $this->container([
            'flaky' => singleton(static function () use (&$attempts): stdClass {
                $attempts++;
                Coroutine::sleep(0.02);

                if ($attempts === 1) {
                    throw new RuntimeException('first build failed');
                }

                return new stdClass();
            }),
        ]);

        $results = $this->concurrently(array_fill(0, 3, static fn(): mixed => $container->get('flaky')));

        self::assertInstanceOf(RuntimeException::class, $results[0]);
        self::assertSame('first build failed', $results[0]->getMessage());
        self::assertInstanceOf(stdClass::class, $results[1]);
        self::assertSame($results[1], $results[2]);
        self::assertSame(2, $attempts);
    }

    #[Test]
    public function aBuildThatAlwaysFailsFailsEveryCallerAndBlocksNone(): void
    {
        $container = $this->container([
            'broken' => singleton(static function (): stdClass {
                Coroutine::sleep(0.01);

                throw new RuntimeException('cannot build');
            }),
        ]);

        $results = $this->concurrently(array_fill(0, 3, static fn(): mixed => $container->get('broken')));

        self::assertCount(3, $results);
        foreach ($results as $result) {
            self::assertInstanceOf(RuntimeException::class, $result);
            self::assertSame('cannot build', $result->getMessage());
        }
    }

    #[Test]
    public function aCycleInsideOneCoroutineStillThrows(): void
    {
        $container = $this->container([
            'a' => singleton(static fn(ContainerInterface $c): mixed => $c->get('b')),
            'b' => singleton(static fn(ContainerInterface $c): mixed => $c->get('a')),
        ]);

        [$result] = $this->concurrently([static fn(): mixed => $container->get('a')]);

        self::assertInstanceOf(DependencyException::class, $result);
        self::assertStringContainsString('Circular dependency', $result->getMessage());
    }

    #[Test]
    public function aCycleAcrossTwoCoroutinesThrowsInsteadOfHanging(): void
    {
        $container = $this->container([
            'a' => singleton($this->needs('b', after: 0.02)),
            'b' => singleton($this->needs('a', after: 0.06)),
        ]);

        $results = $this->concurrently([
            static fn(): mixed => $container->get('a'),
            static fn(): mixed => $container->get('b'),
        ]);

        self::assertCount(2, $results);
        self::assertInstanceOf(DependencyException::class, $results[0]);
        self::assertInstanceOf(ContainerException::class, $results[1]);
        self::assertSame(
            "Circular dependency detected across coroutines while resolving 'a': b -> a -> b.",
            $results[1]->getMessage(),
        );
    }

    #[Test]
    public function aCycleAcrossThreeCoroutinesNamesTheWholeChain(): void
    {
        $container = $this->container([
            'a' => singleton($this->needs('b', after: 0.02)),
            'b' => singleton($this->needs('c', after: 0.04)),
            'c' => singleton($this->needs('a', after: 0.06)),
        ]);

        $results = $this->concurrently([
            static fn(): mixed => $container->get('a'),
            static fn(): mixed => $container->get('b'),
            static fn(): mixed => $container->get('c'),
        ]);

        self::assertCount(3, $results);
        self::assertInstanceOf(ContainerException::class, $results[2]);
        self::assertSame(
            "Circular dependency detected across coroutines while resolving 'a': c -> a -> b -> c.",
            $results[2]->getMessage(),
        );
    }

    #[Test]
    public function aWaiterCancelledMidWaitGoesBackToWaitingAndGetsTheSingleton(): void
    {
        $builds = 0;
        $container = $this->container([
            'slow' => singleton(static function () use (&$builds): stdClass {
                $builds++;
                Coroutine::sleep(0.1);

                return new stdClass();
            }),
        ]);
        $finished = self::log();
        $cancelled = false;

        Coroutine\run(static function () use ($container, $finished, &$cancelled): void {
            $resolve = static function (string $name) use ($container, $finished): void {
                $container->get('slow');
                $finished->append($name);
            };
            Coroutine::create($resolve, 'builder');
            $waiter = Coroutine::create($resolve, 'waiter');
            self::assertIsInt($waiter);

            Coroutine::sleep(0.02);
            $cancelled = Coroutine::cancel($waiter);
            $finished->append('cancel sent');
        });

        self::assertTrue($cancelled);
        self::assertCount(3, $finished);
        self::assertSame('cancel sent', $finished[0]);
        self::assertSame(1, $builds);
    }

    #[Test]
    public function concurrentMakeOfOneNameBuildsEachCallerItsOwnInstance(): void
    {
        $container = $this->container([
            'report' => factory(static function (): stdClass {
                Coroutine::sleep(0.02);

                return new stdClass();
            }),
        ]);

        [$first, $second] = $this->concurrently([
            static fn(): mixed => $container->make('report'),
            static fn(): mixed => $container->make('report'),
        ]);

        self::assertInstanceOf(stdClass::class, $first);
        self::assertInstanceOf(stdClass::class, $second);
        self::assertNotSame($first, $second);
    }

    #[Test]
    public function resolutionOutsideACoroutineIsUntouched(): void
    {
        $container = $this->container(['plain' => singleton(static fn(): stdClass => new stdClass())]);

        self::assertSame($container->get('plain'), $container->get('plain'));
    }

    /**
     * @return ArrayObject<int, string>
     */
    private static function log(): ArrayObject
    {
        return new ArrayObject();
    }

    /**
     * A factory that suspends, then asks the container for another entry.
     *
     * @return Closure(ContainerInterface): mixed
     */
    private function needs(string $id, float $after): Closure
    {
        return static function (ContainerInterface $c) use ($id, $after): mixed {
            Coroutine::sleep($after);

            return $c->get($id);
        };
    }

    /**
     * @param array<string, mixed> $definitions
     */
    private function container(array $definitions): ScopedContainer
    {
        return new ContainerBuilder()
            ->withContextProvider(new SwooleContextProvider())
            ->addDefinitions($definitions)
            ->build();
    }

    /**
     * Runs every task in its own coroutine and returns each one's value, or the throwable it raised, in task order.
     *
     * @param list<Closure(): mixed> $tasks
     *
     * @return array<int, mixed>
     */
    private function concurrently(array $tasks): array
    {
        $results = [];

        Coroutine\run(static function () use ($tasks, &$results): void {
            $group = new WaitGroup();

            foreach ($tasks as $index => $task) {
                $group->add();
                Coroutine::create(static function () use ($task, $index, &$results, $group): void {
                    try {
                        $results[$index] = $task();
                    } catch (Throwable $failure) {
                        $results[$index] = $failure;
                    } finally {
                        $group->done();
                    }
                });
            }

            self::assertTrue($group->wait(5.0), 'A coroutine never finished: resolution hung.');
        });

        ksort($results);

        return $results;
    }
}
