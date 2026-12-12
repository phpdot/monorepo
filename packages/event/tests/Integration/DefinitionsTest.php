<?php

declare(strict_types=1);

/**
 * The package loads the listeners of the configured directories by itself: the application sets
 * only where they are.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Tests\Integration;

use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\ScopedContainer;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\EventSerializerInterface;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Event\Cli\ListCommand;
use PHPdot\Event\Config\EventConfig;
use PHPdot\Event\EventDispatcher;
use PHPdot\Event\Exception\EventException;
use PHPdot\Event\Exception\ListenerException;
use PHPdot\Event\ListenerProvider;
use PHPdot\Event\Tests\Fixtures\Discovery\Valid\AuditSink;
use PHPdot\Event\Tests\Fixtures\Discovery\Valid\SendWelcomeEmail;
use PHPdot\Event\Tests\Fixtures\Discovery\Valid\UserRegistered;
use PHPdot\Event\Tests\Support\CountingSerializer;
use PHPdot\Event\Tests\Support\RecordingStore;
use PHPdot\Event\Tests\Support\RecordingTracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class DefinitionsTest extends TestCase
{
    private const string VALID = __DIR__ . '/../Fixtures/Discovery/Valid';

    #[Test]
    public function theProviderTheContainerBuildsHoldsTheListenersOfTheConfiguredDirectories(): void
    {
        $container = $this->container([self::VALID]);
        $provider = $container->get(ListenerProvider::class);
        self::assertInstanceOf(ListenerProvider::class, $provider);

        self::assertSame(
            [SendWelcomeEmail::class, AuditSink::class],
            array_column($provider->entriesForEvent($this->registered()), 'handlerClass'),
        );
        self::assertSame($provider, $container->get(ListenerProvider::class), 'found once for the process');
    }

    #[Test]
    public function anAsyncListenerFoundThatWayIsRecordedInTheStore(): void
    {
        $store = new RecordingStore();
        $dispatcher = $this->container([self::VALID], $store)->get(EventDispatcher::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);

        $dispatcher->dispatch($this->registered());

        self::assertSame([AuditSink::class], array_column($store->recorded(), 'listener'));
    }

    #[Test]
    public function anAsyncListenerWithNoStoreBoundIsRefusedWhenTheProviderIsBuilt(): void
    {
        $container = new ContainerBuilder()
            ->addDefinitions([EventConfig::class => new EventConfig([self::VALID])])
            ->addDefinitionsFromFile(dirname(__DIR__, 2) . '/di.php')
            ->build();

        $this->expectException(ListenerException::class);
        $this->expectExceptionMessage('is bound');

        $container->get(ListenerProvider::class);
    }

    #[Test]
    public function aWrongDirectoryIsRefusedWhenTheProviderIsBuilt(): void
    {
        $this->expectException(EventException::class);

        $this->container(['/no/such/place'])->get(ListenerProvider::class);
    }

    #[Test]
    public function theListCommandShowsThem(): void
    {
        $command = $this->container([self::VALID])->get(ListCommand::class);
        self::assertInstanceOf(ListCommand::class, $command);
        $tester = new CommandTester($command);

        $tester->execute([]);

        self::assertStringContainsString('SendWelcomeEmail', $tester->getDisplay());
    }

    /**
     * @param list<string> $paths
     */
    private function container(array $paths, RecordingStore $store = new RecordingStore()): ScopedContainer
    {
        return new ContainerBuilder()
            ->addDefinitions([
                EventConfig::class => new EventConfig($paths),
                TracerInterface::class => new RecordingTracer(),
                PublicationStoreInterface::class => $store,
                EventSerializerInterface::class => new CountingSerializer(),
            ])
            ->addDefinitionsFromFile(dirname(__DIR__, 2) . '/di.php')
            ->build();
    }

    private function registered(): UserRegistered
    {
        return new UserRegistered(new Envelope('e-1', '2026-12-13T10:00:00+00:00', null, 'user:1', ''), '1');
    }
}
