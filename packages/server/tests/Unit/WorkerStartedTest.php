<?php

declare(strict_types=1);

namespace PHPdot\Server\Tests\Unit;

use PHPdot\Server\Event\WorkerStarted;
use PHPdot\Server\Server;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

use function Swoole\Coroutine\run;

use Swoole\Runtime;
use Swoole\Timer;

final class WorkerStartedTest extends TestCase
{
    #[Test]
    public function nobodyElseRunsWhileItReads(): void
    {
        $between = [];

        run(function () use (&$between): void {
            $others = 0;
            $other = Timer::tick(1, static function () use (&$others): void {
                ++$others;
            });
            self::assertIsInt($other);
            $read = static function () use (&$others, &$between): void {
                $before = $others;

                for ($until = microtime(true) + 0.05; microtime(true) < $until;) {
                    file_get_contents(__FILE__);
                }

                $between[] = $others - $before;
            };

            $this->started()->undisturbed($read);
            $read();
            Timer::clear($other);
        });

        self::assertSame(0, $between[0]);
        self::assertGreaterThan(0, $between[1], 'with the hooks on the same reads let others run');
    }

    #[Test]
    public function theHooksAreBackWhateverHappened(): void
    {
        $flags = [];
        $said = '';

        run(function () use (&$flags, &$said): void {
            $flags[] = Runtime::getHookFlags();

            try {
                $this->started()->undisturbed(static function () use (&$flags): void {
                    $flags[] = Runtime::getHookFlags();

                    throw new RuntimeException('it failed');
                });
            } catch (RuntimeException $failure) {
                $said = $failure->getMessage();
            }

            $flags[] = Runtime::getHookFlags();
        });

        self::assertSame('it failed', $said, 'what the work throws is not kept from its caller');
        self::assertNotSame(0, $flags[0]);
        self::assertSame([$flags[0], 0, $flags[0]], $flags);
    }

    #[Test]
    public function outsideACoroutineTheHooksStayAsTheyAre(): void
    {
        run(static fn(): null => null);
        $isDone = false;
        $this->started()->undisturbed(static function () use (&$isDone): void {
            $isDone = true;
        });

        self::assertTrue($isDone);
        self::assertIsResource(proc_open(['true'], [], $pipes), 'a hooked function called outside a coroutine fails');
    }

    private function started(): WorkerStarted
    {
        return new WorkerStarted(new Server(self::createStub(ContainerInterface::class)), 0);
    }
}
