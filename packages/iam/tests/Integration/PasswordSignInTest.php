<?php

declare(strict_types=1);

/**
 * A sign-in over the hasher phpdot/password binds, in a container wired from the two packages' own attributes and
 * providers: what one hashes when a password is chosen, the other proves when it is entered.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Integration;

use PHPdot\Cache\Config\CacheConfig;
use PHPdot\Config\Configuration;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Definition\ScopedDefinition;
use PHPdot\Container\Scanner\AttributeScanner;
use PHPdot\Contracts\Security\PasswordHasherInterface;
use PHPdot\Iam\Authentication\AuthenticationEngine;
use PHPdot\Iam\Authentication\AuthenticationResult;
use PHPdot\Iam\Authentication\Contract\CredentialsProviderInterface;
use PHPdot\Iam\Authentication\Contract\PendingAuthStoreInterface;
use PHPdot\Iam\Authentication\PasswordCredentials;
use PHPdot\Iam\Authentication\StoredCredentials;
use PHPdot\Iam\IamDefinitions;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPdot\Iam\Tests\Support\ArrayCache;
use PHPdot\Iam\Tests\Unit\Authentication\MemoryPendingAuthStore;
use PHPdot\Package\PackageManager;
use PHPdot\Password\Config\PasswordConfig;
use PHPdot\Password\PasswordHasher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;

final class PasswordSignInTest extends TestCase
{
    private const string PASSWORD = 'Correct-Horse-7-Battery';

    /**
     * @var array<string, string> The hash each account keeps, by the address it signs in with
     */
    private array $kept = [];

    #[Test]
    public function thePasswordAnAccountChoseSignsItInAndNoOtherDoes(): void
    {
        $container = $this->container(new PasswordConfig(pepper: 'one', memoryCost: 8, timeCost: 1));
        $this->kept['ada@example.com'] = $this->hasher($container)->hash(self::PASSWORD);

        $signedIn = $this->signIn($container, 'ada@example.com', self::PASSWORD);

        self::assertTrue($signedIn->isAuthenticated());
        self::assertSame('ada@example.com', $signedIn->identity?->id());

        $wrong = $this->signIn($container, 'ada@example.com', self::PASSWORD . '!');
        $unknown = $this->signIn($container, 'bob@example.com', self::PASSWORD);

        self::assertTrue($wrong->isFailed());
        self::assertTrue($unknown->isFailed());
        self::assertSame($wrong->reason, $unknown->reason, 'the answer does not say whether the account exists');
    }

    #[Test]
    public function aNewPepperKeepsEveryAccountSignedUpBeforeIt(): void
    {
        $before = $this->container(new PasswordConfig(pepper: 'one', memoryCost: 8, timeCost: 1));
        $this->kept['ada@example.com'] = $this->hasher($before)->hash(self::PASSWORD);

        $rotated = $this->container(new PasswordConfig(pepper: 'two', pepperId: 2, olderPeppers: [1 => 'one'], memoryCost: 8, timeCost: 1));

        self::assertTrue($this->signIn($rotated, 'ada@example.com', self::PASSWORD)->isAuthenticated());
        self::assertTrue($this->hasher($rotated)->needsRehash($this->kept['ada@example.com']));

        $lost = $this->container(new PasswordConfig(pepper: 'two', pepperId: 2, memoryCost: 8, timeCost: 1));

        self::assertTrue($this->signIn($lost, 'ada@example.com', self::PASSWORD)->isFailed());
    }

    private function signIn(ContainerInterface $container, string $address, string $password): AuthenticationResult
    {
        $engine = $container->get(AuthenticationEngine::class);
        self::assertInstanceOf(AuthenticationEngine::class, $engine);

        return $engine->attempt(new PasswordCredentials($address, $password));
    }

    private function hasher(ContainerInterface $container): PasswordHasherInterface
    {
        $hasher = $container->get(PasswordHasherInterface::class);
        self::assertInstanceOf(PasswordHasher::class, $hasher, 'phpdot/password binds the contract iam asks for');

        return $hasher;
    }

    /**
     * Both packages as an application has them, with the accounts, the cache and the session it brings itself.
     */
    private function container(PasswordConfig $password): ContainerInterface
    {
        $dir = sys_get_temp_dir() . '/phpdot_iam_password_' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/iam.php', '<?php return ' . var_export(['stages' => ['password'], 'throttle' => 'none', 'policy' => 'none'], true) . ';');

        try {
            $provided = IamDefinitions::definitions(new Configuration($dir), new PackageManager($dir)->loadedManifest());
        } finally {
            unlink($dir . '/iam.php');
            rmdir($dir);
        }

        return new ContainerBuilder()
            ->addDefinitions([
                ...self::boundByPassword(),
                ...$provided,
                PasswordConfig::class => $password,
                CacheConfig::id(null) => new ArrayCache(time(...)),
                PendingAuthStoreInterface::class => new MemoryPendingAuthStore(),
                CredentialsProviderInterface::class => $this->accounts(),
            ])
            ->build();
    }

    /**
     * The contracts phpdot/password binds by attribute, as phpdot/package reads them.
     *
     * @return array<string, ScopedDefinition>
     */
    private static function boundByPassword(): array
    {
        $bound = [];

        foreach (new AttributeScanner()->scanDirectory(dirname((string) new ReflectionClass(PasswordHasher::class)->getFileName())) as $class => $scope) {
            self::assertTrue(class_exists($class));

            foreach (new ReflectionClass($class)->getAttributes(Binds::class) as $binds) {
                $bound[$binds->newInstance()->interface] = new ScopedDefinition($scope, implementation: $class);
            }
        }

        return $bound;
    }

    private function accounts(): CredentialsProviderInterface
    {
        return new class ($this->kept) implements CredentialsProviderInterface {
            /**
             * @param array<string, string> $kept
             */
            public function __construct(
                private array &$kept,
            ) {}

            public function findByIdentifier(string $identifier): StoredCredentials|null
            {
                return isset($this->kept[$identifier]) ? new StoredCredentials(new UserIdentity($identifier), $this->kept[$identifier]) : null;
            }
        };
    }
}
