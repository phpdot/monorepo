<?php

declare(strict_types=1);

namespace PHPdot\Event\Tests\Unit\Bridge;

use PHPdot\Event\Bridge\ListenersAtStart;
use PHPdot\Event\ListenerProvider;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerStarted;
use PHPdot\Server\Server;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionNamedType;
use stdClass;

final class ListenersAtStartTest extends TestCase
{
    #[Test]
    public function theyAreFoundAsTheWorkerStarts(): void
    {
        self::assertSame([ListenerProvider::class], $this->builtBy(true));
    }

    #[Test]
    public function anApplicationThatWiredNoneStartsAllTheSame(): void
    {
        self::assertSame([], $this->builtBy(false));
    }

    #[Test]
    public function theServerFindsItAsAListenerOfTheWorkerStartedEvent(): void
    {
        $class = new ReflectionClass(ListenersAtStart::class);
        $event = $class->getMethod('__invoke')->getParameters()[0]->getType();

        self::assertCount(1, $class->getAttributes(ServerListener::class));
        self::assertInstanceOf(ReflectionNamedType::class, $event);
        self::assertSame(WorkerStarted::class, $event->getName());
    }

    /**
     * @return list<string>
     */
    private function builtBy(bool $isWired): array
    {
        $built = [];
        $container = self::createStub(ContainerInterface::class);
        $container->method('has')->willReturn($isWired);
        $container->method('get')->willReturnCallback(static function (string $id) use (&$built): object {
            $built[] = $id;

            return new stdClass();
        });

        new ListenersAtStart($container)(new WorkerStarted(new Server($container), 3));

        return $built;
    }
}
