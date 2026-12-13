<?php

declare(strict_types=1);

namespace PHPdot\Iam\Tests\Integration;

use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\scoped;
use function PHPdot\Container\singleton;

use PHPdot\Container\Testing\TestContextProvider;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Authorization\Contract\AssignmentRepositoryInterface;
use PHPdot\Iam\Authorization\Contract\AuthorizerInterface;
use PHPdot\Iam\Authorization\Contract\PermissionCatalogInterface;
use PHPdot\Iam\Authorization\Contract\PermissionProviderInterface;
use PHPdot\Iam\Authorization\Contract\PermissionRepositoryInterface;
use PHPdot\Iam\Authorization\Contract\RoleManagerInterface;
use PHPdot\Iam\Authorization\Contract\RoleRepositoryInterface;
use PHPdot\Iam\Authorization\DefaultAuthorizer;
use PHPdot\Iam\Authorization\DefaultRoleManager;
use PHPdot\Iam\Authorization\Discovery\DiscoveredPermission;
use PHPdot\Iam\Authorization\MemoryPermissionCatalog;
use PHPdot\Iam\Authorization\RepositoryPermissionProvider;
use PHPdot\Iam\Authorization\SeedAssignmentRepository;
use PHPdot\Iam\Authorization\SeedPermissionRepository;
use PHPdot\Iam\Authorization\SeedRoleRepository;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Passkeys\Contract\PasskeyStoreInterface;
use PHPdot\Iam\Passkeys\DatabasePasskeyStore;
use PHPdot\Iam\Passkeys\PasskeyRecords;
use PHPdot\Iam\Tests\Support\TickingClock;
use PHPdot\WebAuthn\Contract\CredentialRecordRepositoryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * Proves the package wires through the real phpdot container: the
 * #[Scoped]/#[Binds] attributes are discovered by a directory scan, the
 * host-implementation seams bind over the seed world, and the scoped manager
 * never captures state across resolutions — the captive-dependency trap the
 * singleton attribute invited.
 */
final class ContainerTest extends TestCase
{
    #[Test]
    public function theAttributeWiringResolvesOverHostSeams(): void
    {
        $requests = new TestContextProvider();
        $container = (new ContainerBuilder())
            ->withContextProvider($requests)
            ->scanAttributesIn(\dirname(__DIR__, 2) . '/src')
            ->addDefinitions([
                AuthorizerInterface::class => scoped(
                    static fn(ContainerInterface $c): DefaultAuthorizer => self::entry($c, DefaultAuthorizer::class, DefaultAuthorizer::class),
                ),
                RoleManagerInterface::class => scoped(
                    static fn(ContainerInterface $c): DefaultRoleManager => self::entry($c, DefaultRoleManager::class, DefaultRoleManager::class),
                ),
                PermissionCatalogInterface::class => scoped(static fn(): MemoryPermissionCatalog => new MemoryPermissionCatalog([
                    new DiscoveredPermission('hr.employee.edit', 'Edit employees', '', false, 'Fixture::class'),
                ])),
                RoleRepositoryInterface::class => scoped(
                    static fn(ContainerInterface $c): SeedRoleRepository => new SeedRoleRepository(
                        self::entry($c, PermissionCatalogInterface::class, PermissionCatalogInterface::class),
                        [],
                        ['guest' => []],
                    ),
                ),
                AssignmentRepositoryInterface::class => scoped(
                    static fn(ContainerInterface $c): SeedAssignmentRepository => new SeedAssignmentRepository(
                        self::entry($c, RoleRepositoryInterface::class, SeedRoleRepository::class),
                        ['user:42' => ['root']],
                    ),
                ),
                PermissionRepositoryInterface::class => scoped(
                    static fn(ContainerInterface $c): SeedPermissionRepository => new SeedPermissionRepository(
                        self::entry($c, PermissionCatalogInterface::class, PermissionCatalogInterface::class),
                    ),
                ),
                PermissionProviderInterface::class => scoped(
                    static fn(ContainerInterface $c): RepositoryPermissionProvider => new RepositoryPermissionProvider(
                        self::entry($c, AssignmentRepositoryInterface::class, AssignmentRepositoryInterface::class),
                        self::entry($c, RoleRepositoryInterface::class, RoleRepositoryInterface::class),
                    ),
                ),
            ])
            ->build();

        $authorizer = $container->get(AuthorizerInterface::class);

        self::assertInstanceOf(DefaultAuthorizer::class, $authorizer);

        $context = $container->get(IdentityContext::class);
        self::assertInstanceOf(IdentityContext::class, $context);
        $context->setCurrent(new UserIdentity(42));

        self::assertTrue($authorizer->has('hr.employee.edit'), 'root is data: the assignment resolves to the full catalog');

        $first = $container->get(RoleManagerInterface::class);
        self::assertInstanceOf(DefaultRoleManager::class, $first);
        self::assertSame($first, $container->get(RoleManagerInterface::class), 'within one request the scoped manager is stable');

        $requests->newContext('next-request');

        self::assertNotSame(
            $first,
            $container->get(RoleManagerInterface::class),
            'the manager is scoped per request, never captured for the worker\'s life',
        );
    }

    #[Test]
    public function thePasskeyServiceAndTheWebauthnServiceKeepTheirRecordsInOneObject(): void
    {
        $container = (new ContainerBuilder())
            ->withContextProvider(new TestContextProvider())
            ->scanAttributesIn(\dirname(__DIR__, 2) . '/src')
            ->addDefinitions([
                DatabaseConnection::class => singleton(static fn(): DatabaseConnection => new DatabaseConnection(new SqliteConfig(database: ':memory:'))),
                IamConfig::class => singleton(static fn(): IamConfig => new IamConfig()),
                ClockInterface::class => singleton(static fn(): TickingClock => new TickingClock()),
                PasskeyStoreInterface::class => scoped(static fn(ContainerInterface $c): mixed => $c->get(DatabasePasskeyStore::class)),
                CredentialRecordRepositoryInterface::class => scoped(static fn(ContainerInterface $c): mixed => $c->get(PasskeyRecords::class)),
            ])
            ->build();

        $records = $container->get(PasskeyRecords::class);

        self::assertInstanceOf(PasskeyRecords::class, $records);
        self::assertSame($records, $container->get(CredentialRecordRepositoryInterface::class), 'a passkey is kept only while the service says one is being added, so both must hold the same records: the alias a host makes from #[Binds] gives the one object of the request');
        self::assertInstanceOf(DatabasePasskeyStore::class, $container->get(PasskeyStoreInterface::class));
    }

    #[Test]
    public function aClockTheHostBindsReachesWhatTakesOneAndWithoutOneItIsTheNativeClock(): void
    {
        $frozen = new TickingClock();

        self::assertSame($frozen, self::clockOfRecords([ClockInterface::class => singleton(static fn(): TickingClock => $frozen)]));
        self::assertInstanceOf(NativeClock::class, self::clockOfRecords([]));
    }

    /**
     * The clock the passkey records were given, in a container built from iam's attributes and these definitions.
     *
     * @param array<string, mixed> $clock
     */
    private static function clockOfRecords(array $clock): mixed
    {
        $container = (new ContainerBuilder())
            ->withContextProvider(new TestContextProvider())
            ->scanAttributesIn(\dirname(__DIR__, 2) . '/src')
            ->addDefinitions([
                DatabaseConnection::class => singleton(static fn(): DatabaseConnection => new DatabaseConnection(new SqliteConfig(database: ':memory:'))),
                IamConfig::class => singleton(static fn(): IamConfig => new IamConfig()),
                PasskeyStoreInterface::class => scoped(static fn(ContainerInterface $c): mixed => $c->get(DatabasePasskeyStore::class)),
                ...$clock,
            ])
            ->build();

        return new \ReflectionProperty(PasskeyRecords::class, 'clock')->getValue(self::entry($container, PasskeyRecords::class, PasskeyRecords::class));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function entry(ContainerInterface $c, string $id, string $type): object
    {
        $entry = $c->get($id);
        self::assertInstanceOf($type, $entry);

        return $entry;
    }
}
