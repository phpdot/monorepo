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

use PHPdot\Config\Configuration;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Definition\ScopedDefinition;
use PHPdot\Container\Scanner\AttributeScanner;
use PHPdot\Container\Scope;

use function PHPdot\Container\scoped;

use PHPdot\Container\ScopedContainer;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Contracts\Event\EventSerializerInterface;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Contracts\Event\PublicationTransportInterface;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Event\EventSerializer;
use PHPdot\Event\Exception\UnstorableEventException;
use PHPdot\EventOutbox\Cli\FailedCommand;
use PHPdot\EventOutbox\Cli\MonitorCommand;
use PHPdot\EventOutbox\Cli\PruneCommand;
use PHPdot\EventOutbox\Cli\RelayCommand;
use PHPdot\EventOutbox\Cli\RetryCommand;
use PHPdot\EventOutbox\Cli\WorkCommand;
use PHPdot\EventOutbox\Contract\RelayInterface;
use PHPdot\EventOutbox\EventOutboxDefinitions;
use PHPdot\EventOutbox\Exception\EventOutboxException;
use PHPdot\EventOutbox\Exception\InvalidConfigurationException;
use PHPdot\EventOutbox\Relay;
use PHPdot\EventOutbox\Store\DatabasePublicationStore;
use PHPdot\EventOutbox\Store\InMemoryPublicationStore;
use PHPdot\EventOutbox\Tests\Support\ArrayTransport;
use PHPdot\EventOutbox\Tests\Support\PasswordResetRequested;
use PHPdot\EventOutbox\Tests\Support\XorCipher;
use PHPdot\Package\PackageManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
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

    #[Test]
    public function theMemoryStoreIsChosenByName(): void
    {
        $container = new ContainerBuilder()->addDefinitions(self::provided(['store' => 'memory']))->build();

        self::assertInstanceOf(InMemoryPublicationStore::class, $container->get(PublicationStoreInterface::class));
    }

    #[Test]
    public function theDatabaseStoreWritesOnTheConnectionTheConfigNames(): void
    {
        $owner = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        $container = new ContainerBuilder()
            ->addDefinitions([...self::provided(['connection' => 'owner']), 'db.owner' => $owner])
            ->build();

        self::assertInstanceOf(DatabasePublicationStore::class, $container->get(PublicationStoreInterface::class));
    }

    #[Test]
    public function aStoreNotOfferedStopsTheBoot(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('database, memory');

        self::provided(['store' => 'redis']);
    }

    #[Test]
    public function withoutATransportTheRelayNamesWhatIsMissing(): void
    {
        $container = new ContainerBuilder()->addDefinitions(self::provided(['store' => 'memory']))->build();

        $this->expectException(EventOutboxException::class);
        $this->expectExceptionMessage('install phpdot/rabbitmq');

        $container->get(RelayInterface::class);
    }

    /**
     * The package's provider over a project whose config/event-outbox.php holds the given keys, beside two sqlite
     * connections.
     *
     * @param array<string, mixed> $outbox
     *
     * @return array<string, mixed>
     */
    private static function provided(array $outbox): array
    {
        $dir = sys_get_temp_dir() . '/phpdot_outbox_definitions_' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/event-outbox.php', '<?php return ' . var_export($outbox, true) . ';');
        file_put_contents($dir . '/database.php', '<?php return ' . var_export(['default' => 'main', 'connections' => ['main' => ['driver' => 'sqlite', 'database' => ':memory:'], 'owner' => ['driver' => 'sqlite', 'database' => ':memory:']]], true) . ';');

        try {
            return EventOutboxDefinitions::definitions(new Configuration($dir), new PackageManager($dir)->loadedManifest());
        } finally {
            unlink($dir . '/event-outbox.php');
            unlink($dir . '/database.php');
            rmdir($dir);
        }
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
                ...self::provided([]),
                DatabaseConnection::class => scoped(static fn(): DatabaseConnection => new DatabaseConnection(new SqliteConfig(database: ':memory:'))),
                PublicationTransportInterface::class => scoped(static fn(): ArrayTransport => new ArrayTransport()),
                EventSerializerInterface::class => scoped(static fn(ContainerInterface $c): EventSerializer => new EventSerializer($c)),
            ])
            ->build();
    }
}
