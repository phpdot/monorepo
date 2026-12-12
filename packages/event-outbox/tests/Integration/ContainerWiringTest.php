<?php

declare(strict_types=1);

/**
 * What a container builds from the package's own attributes: every command over the publications has all it needs, and a serializer
 * finds the cipher the application bound.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Tests\Integration;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Definition\ScopedDefinition;
use PHPdot\Container\Scanner\AttributeScanner;
use PHPdot\Container\Scope;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Contracts\Event\PublicationTransportInterface;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\EventOutbox\Cli\FailedCommand;
use PHPdot\EventOutbox\Cli\MonitorCommand;
use PHPdot\EventOutbox\Cli\PruneCommand;
use PHPdot\EventOutbox\Cli\RelayCommand;
use PHPdot\EventOutbox\Cli\RetryCommand;
use PHPdot\EventOutbox\Cli\WorkCommand;
use PHPdot\EventOutbox\Contract\RelayInterface;
use PHPdot\EventOutbox\EventSerializer;
use PHPdot\EventOutbox\Exception\UnstorableEventException;
use PHPdot\EventOutbox\Relay;
use PHPdot\EventOutbox\Tests\Support\ArrayTransport;
use PHPdot\EventOutbox\Tests\Support\PasswordResetRequested;
use PHPdot\EventOutbox\Tests\Support\XorCipher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ContainerWiringTest extends TestCase
{
    /**
     * @param class-string $command
     */
    #[Test]
    #[TestWith([FailedCommand::class])]
    #[TestWith([MonitorCommand::class])]
    #[TestWith([PruneCommand::class])]
    #[TestWith([RelayCommand::class])]
    #[TestWith([RetryCommand::class])]
    #[TestWith([WorkCommand::class])]
    public function everyCommandOverThePublicationsIsBuiltOnceATransportIsBound(string $command): void
    {
        self::assertInstanceOf($command, $this->wired()->get($command));
    }

    #[Test]
    public function theRelayLivesAsLongAsTheStoreItReads(): void
    {
        $container = $this->wired();

        self::assertSame(Scope::SCOPED, $container->scope(RelayInterface::class));
        self::assertSame($container->scope(PublicationStoreInterface::class), $container->scope(RelayInterface::class));
        self::assertInstanceOf(Relay::class, $container->get(RelayInterface::class));
    }

    #[Test]
    public function aSerializerBuiltByTheContainerEncryptsWithTheBoundCipher(): void
    {
        $serializer = new ContainerBuilder()
            ->addDefinitions([CipherInterface::class => new XorCipher()])
            ->build()
            ->get(EventSerializer::class);

        self::assertInstanceOf(EventSerializer::class, $serializer);

        $serializer->validate(PasswordResetRequested::class);
    }

    #[Test]
    public function aSerializerBuiltByTheContainerWithNoCipherBoundRefusesASensitiveEvent(): void
    {
        $serializer = new ContainerBuilder()->build()->get(EventSerializer::class);

        self::assertInstanceOf(EventSerializer::class, $serializer);

        $this->expectException(UnstorableEventException::class);
        $this->expectExceptionMessage('no cipher is bound');

        $serializer->validate(PasswordResetRequested::class);
    }

    /**
     * The package as phpdot/package wires it, with what the application and the other packages bind.
     */
    private function wired(): ScopedContainer
    {
        $src = dirname(__DIR__, 2) . '/src';
        $bound = [];

        foreach (new AttributeScanner()->scanDirectory($src) as $class => $scope) {
            self::assertTrue(class_exists($class));

            foreach (new ReflectionClass($class)->getAttributes(Binds::class) as $binds) {
                $bound[$binds->newInstance()->interface] = new ScopedDefinition($scope, implementation: $class);
            }
        }

        return new ContainerBuilder()
            ->scanAttributesIn($src)
            ->addDefinitions([
                ...$bound,
                DatabaseConnection::class => scoped(static fn(): DatabaseConnection => new DatabaseConnection(new SqliteConfig(database: ':memory:'))),
                PublicationTransportInterface::class => scoped(static fn(): ArrayTransport => new ArrayTransport()),
            ])
            ->build();
    }
}
