<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Realtime\SocketStandingInterface;
use PHPdot\Contracts\Security\CurrentActorInterface;
use PHPdot\Iam\Authentication\AllowAfterIdentificationPolicy;
use PHPdot\Iam\Authentication\CacheSignInCutoff;
use PHPdot\Iam\Authentication\Contract\AuthenticationPolicyInterface;
use PHPdot\Iam\Authentication\Contract\IdentityReconstructorInterface;
use PHPdot\Iam\Authentication\Contract\IdentityRevalidatorInterface;
use PHPdot\Iam\Authentication\Contract\LoginThrottleInterface;
use PHPdot\Iam\Authentication\Contract\SignInCutoffInterface;
use PHPdot\Iam\Authentication\NullThrottle;
use PHPdot\Iam\Authorization\Contract\PermissionCatalogInterface;
use PHPdot\Iam\Authorization\Discovery\DiscoveredPermission;
use PHPdot\Iam\Authorization\Discovery\IamDeclarations;
use PHPdot\Iam\Authorization\Discovery\IamScan;
use PHPdot\Iam\Exception\DuplicatePermissionException;
use PHPdot\Iam\Exception\IamException;
use PHPdot\Iam\Exception\InvalidPermissionKeyException;
use PHPdot\Iam\IamDefinitions;
use PHPdot\Iam\Identities\Contract\Identity\IdentityInterface;
use PHPdot\Iam\Identities\CurrentActor;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Sessions\SessionStanding;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Package\PackageManager;
use PHPdot\WebAuthn\Authentication\WebauthnIdentityProviderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use RuntimeException;
use Throwable;

final class IamDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_iam_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function aSignInWithoutAThrottleOrASecondAskIsOnlyByName(): void
    {
        $container = $this->container(['throttle' => 'none', 'policy' => 'none']);

        self::assertInstanceOf(NullThrottle::class, $container->get(LoginThrottleInterface::class));
        self::assertInstanceOf(AllowAfterIdentificationPolicy::class, $container->get(AuthenticationPolicyInterface::class));
    }

    #[Test]
    public function cutOffsAreKeptInTheNamedStore(): void
    {
        $store = new ArrayCache(static fn(): int => 1_800_000_000);
        $cutoff = $this->container(['cutoffStore' => 'shared'], ['cache.shared' => $store], ['stores' => ['shared' => ['driver' => 'array']]])->get(SignInCutoffInterface::class);

        self::assertInstanceOf(CacheSignInCutoff::class, $cutoff);

        $cutoff->mark('ada', 'user');

        self::assertCount(1, $store->kept);
    }

    #[Test]
    public function aCutOffStoreTheProjectDoesNotDefineStopsTheBoot(): void
    {
        $this->expectException(IamException::class);
        $this->expectExceptionMessage("the cache store 'shared', which config/cache.php does not define");

        $this->container(['cutoffStore' => 'shared']);
    }

    #[Test]
    public function withoutTheApplicationsAccountStandingNoSignedInIdentityIsRevalidated(): void
    {
        $this->expectException(IamException::class);
        $this->expectExceptionMessage('AccountStandingInterface');

        $this->container([])->get(IdentityRevalidatorInterface::class);
    }

    #[Test]
    public function thePermissionCatalogIsDiscoveredFromTheConfiguredFolders(): void
    {
        $catalog = $this->container(['discoveryPaths' => [$this->dir]])->get(PermissionCatalogInterface::class);

        self::assertInstanceOf(PermissionCatalogInterface::class, $catalog);
        self::assertSame([], $catalog->all(), 'no Permissions.php under the folder, no permission');
    }

    #[Test]
    public function optimizeKeepsWhatAScanFinds(): void
    {
        $folder = dirname(__DIR__) . '/Fixtures/Scan/Valid';
        file_put_contents($this->dir . '/iam.php', '<?php return ' . var_export(['discoveryPaths' => [$folder]], true) . ';');

        $kept = new IamDeclarations()->discover(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest());

        self::assertSame([$folder], $kept['paths']);
        self::assertEquals(new IamScan()->run([$folder]), IamDeclarations::restore($kept['found']));
    }

    #[Test]
    public function keptDeclarationsBuildTheCatalogWithoutScanning(): void
    {
        new PackageManager($this->dir)->cache(IamDeclarations::NAME, KeptDiscovery::of([$this->dir . '/no-such-folder'], [
            'permissions' => [['key' => 'probe.thing.view', 'name' => 'View', 'description' => '', 'root' => false, 'declaredBy' => 'Probe::VIEW']],
            'policies' => [],
        ]));

        $catalog = $this->container(['discoveryPaths' => [$this->dir . '/no-such-folder']])->get(PermissionCatalogInterface::class);

        self::assertInstanceOf(PermissionCatalogInterface::class, $catalog);
        self::assertSame(['probe.thing.view'], array_map(static fn(DiscoveredPermission $one): string => $one->key, $catalog->all()));
    }

    #[Test]
    public function declarationsKeptForOtherFoldersAreNeverRead(): void
    {
        new PackageManager($this->dir)->cache(IamDeclarations::NAME, KeptDiscovery::of(['/app/Site', '/app/Demo'], ['permissions' => [], 'policies' => []]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('than config names now (/app/Site)');

        $this->container(['discoveryPaths' => ['/app/Site']])->get(PermissionCatalogInterface::class);
    }

    /**
     * @return iterable<string, array{array<mixed>, class-string<Throwable>}>
     */
    public static function brokenKeptDeclarations(): iterable
    {
        $permission = ['key' => 'probe.thing.view', 'name' => 'View', 'description' => '', 'root' => false, 'declaredBy' => 'Probe::VIEW'];

        yield 'a malformed key' => [['permissions' => [['key' => 'Not A Key'] + $permission], 'policies' => []], InvalidPermissionKeyException::class];
        yield 'a key twice' => [['permissions' => [$permission, $permission], 'policies' => []], DuplicatePermissionException::class];
        yield 'root not a bool' => [['permissions' => [['root' => 'yes'] + $permission], 'policies' => []], IamException::class];
        yield 'a policy that is gone' => [['permissions' => [], 'policies' => [['policy' => 'Acme\\GonePolicy', 'resource' => 'Acme\\Thing']]], IamException::class];
    }

    /**
     * @param array<mixed> $kept
     * @param class-string<Throwable> $refusal
     */
    #[Test]
    #[DataProvider('brokenKeptDeclarations')]
    public function keptDeclarationsObeyTheLawsAScanDoes(array $kept, string $refusal): void
    {
        $this->expectException($refusal);

        IamDeclarations::restore($kept);
    }

    #[Test]
    public function aPasskeysHandleMapsBackToItsIdentity(): void
    {
        $identities = $this->container([], [IdentityReconstructorInterface::class => new class implements IdentityReconstructorInterface {
            public function reconstruct(int|string|null $id, string $type): IdentityInterface
            {
                return new UserIdentity((string) $id);
            }
        }])->get(WebauthnIdentityProviderInterface::class);

        self::assertInstanceOf(WebauthnIdentityProviderInterface::class, $identities);

        $user = $identities->webauthnUserFor(new UserIdentity('ada'));

        self::assertNotNull($user);
        self::assertSame('ada', $identities->identityForUserHandle($user->handle)?->id());
        self::assertNull($identities->identityForUserHandle('not-a-handle'));
    }

    #[Test]
    public function iamAnswersWhoIsActingAndWhetherASocketsSessionStands(): void
    {
        self::assertSame(CurrentActorInterface::class, new ReflectionClass(CurrentActor::class)->getAttributes(Binds::class)[0]->newInstance()->interface);
        self::assertSame(SocketStandingInterface::class, new ReflectionClass(SessionStanding::class)->getAttributes(Binds::class)[0]->newInstance()->interface);
    }

    /**
     * @param array<string, mixed> $iam
     * @param array<string, object> $bound
     * @param array<string, mixed> $cache
     */
    private function container(array $iam, array $bound = [], array $cache = []): ContainerInterface
    {
        file_put_contents($this->dir . '/iam.php', '<?php return ' . var_export($iam, true) . ';');
        file_put_contents($this->dir . '/cache.php', '<?php return ' . var_export($cache, true) . ';');

        return new ContainerBuilder()
            ->addDefinitions([...IamDefinitions::definitions(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest()), ...$bound])
            ->build();
    }
}
