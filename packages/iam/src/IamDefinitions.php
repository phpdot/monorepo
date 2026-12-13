<?php

declare(strict_types=1);

/**
 * iam's choices by name from config/iam.php: the sign-in's stages, its policy and throttle, where sign-in cut-offs
 * are kept, the permission catalog discovered from each app's Permissions.php, the session-and-account standing of a
 * signed-in identity, and passkeys' identities when phpdot/webauthn is installed. The application binds who its
 * people are (CredentialsProviderInterface, IdentityReconstructorInterface), how a code is mailed
 * (CodeDeliveryInterface), whether an account still stands (AccountStandingInterface) and its reserved usernames.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam;

use PHPdot\Cache\Config\CacheConfig;

use function PHPdot\Container\scoped;
use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Iam\Authentication\AllowAfterIdentificationPolicy;
use PHPdot\Iam\Authentication\AuthenticationEngine;
use PHPdot\Iam\Authentication\CacheSignInCutoff;
use PHPdot\Iam\Authentication\Contract\AccountStandingInterface;
use PHPdot\Iam\Authentication\Contract\AuthenticationPolicyInterface;
use PHPdot\Iam\Authentication\Contract\AuthenticationStageInterface;
use PHPdot\Iam\Authentication\Contract\IdentityRevalidatorInterface;
use PHPdot\Iam\Authentication\Contract\LoginThrottleInterface;
use PHPdot\Iam\Authentication\Contract\PendingAuthStoreInterface;
use PHPdot\Iam\Authentication\Contract\SignInCutoffInterface;
use PHPdot\Iam\Authentication\NullThrottle;
use PHPdot\Iam\Authentication\SignInThrottle;
use PHPdot\Iam\Authentication\Stages\BackupCodeStage;
use PHPdot\Iam\Authentication\Stages\EmailCodeStage;
use PHPdot\Iam\Authentication\Stages\OAuthStage;
use PHPdot\Iam\Authentication\Stages\PasskeyStage;
use PHPdot\Iam\Authentication\Stages\PasswordStage;
use PHPdot\Iam\Authentication\Stages\TotpStage;
use PHPdot\Iam\Authorization\Contract\PermissionCatalogInterface;
use PHPdot\Iam\Authorization\Contract\PolicyCatalogInterface;
use PHPdot\Iam\Authorization\Discovery\DiscoveredPermission;
use PHPdot\Iam\Authorization\Discovery\DiscoveredPolicy;
use PHPdot\Iam\Authorization\Discovery\IamDeclarations;
use PHPdot\Iam\Authorization\Discovery\IamScan;
use PHPdot\Iam\Authorization\MemoryPermissionCatalog;
use PHPdot\Iam\Authorization\MemoryPolicyCatalog;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\NewDevicePolicy;
use PHPdot\Iam\Exception\IamException;
use PHPdot\Iam\Passkeys\PasskeyIdentities;
use PHPdot\Iam\Sessions\StandingRevalidator;
use PHPdot\RateLimit\RateLimiter;
use PHPdot\WebAuthn\Authentication\WebauthnIdentityProviderInterface;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Clock\NativeClock;

#[Definitions]
final class IamDefinitions implements DefinitionsProviderInterface
{
    /**
     * The stage that proves each factor config/iam.php may name.
     */
    public const array STAGES = [
        'password' => PasswordStage::class,
        'device' => EmailCodeStage::class,
        'totp' => TotpStage::class,
        'backup' => BackupCodeStage::class,
        'passkey' => PasskeyStage::class,
        'provider' => OAuthStage::class,
    ];

    /**
     * The id the scan of the apps' Permissions.php is kept under, once per worker.
     */
    private const string DISCOVERED = 'iam.discovered';

    /**
     * @throws IamException When a choice needs a package that is not installed, or a store config/cache.php lacks
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $iam = $config->dto('iam', IamConfig::class);

        if ($iam->throttle === 'standard' && !class_exists(RateLimiter::class)) {
            throw new IamException("config/iam.php counts sign-in attempts with the standard throttle, which needs phpdot/rate-limit; install it, or name 'none' to sign in without a throttle.");
        }

        if (!class_exists(CacheConfig::class)) {
            throw new IamException('iam keeps sign-in cut-offs in a phpdot/cache store; install phpdot/cache.');
        }

        if ($iam->cutoffStore !== null && !array_key_exists($iam->cutoffStore, $config->dto('cache', CacheConfig::class)->stores)) {
            throw new IamException("config/iam.php keeps sign-in cut-offs in the cache store '{$iam->cutoffStore}', which config/cache.php does not define.");
        }

        $cutoffStore = CacheConfig::id($iam->cutoffStore);
        $definitions = [
            self::DISCOVERED => singleton(static function (ContainerInterface $c) use ($iam, $manifest): array {
                $kept = KeptDiscovery::found($manifest, IamDeclarations::NAME, $iam->discoveryPaths);

                return $kept === null ? self::get($c, IamScan::class)->run($iam->discoveryPaths) : IamDeclarations::restore($kept);
            }),
            PermissionCatalogInterface::class => singleton(static function (ContainerInterface $c): PermissionCatalogInterface {
                $found = $c->get(self::DISCOVERED);

                return new MemoryPermissionCatalog(is_array($found) && is_array($found['permissions'] ?? null) ? array_values(array_filter($found['permissions'], static fn(mixed $one): bool => $one instanceof DiscoveredPermission)) : []);
            }),
            PolicyCatalogInterface::class => singleton(static function (ContainerInterface $c): PolicyCatalogInterface {
                $found = $c->get(self::DISCOVERED);

                return new MemoryPolicyCatalog(is_array($found) && is_array($found['policies'] ?? null) ? array_values(array_filter($found['policies'], static fn(mixed $one): bool => $one instanceof DiscoveredPolicy)) : []);
            }),
            LoginThrottleInterface::class => $iam->throttle === 'none'
                ? singleton(static fn(): LoginThrottleInterface => new NullThrottle())
                : scoped(SignInThrottle::class),
            AuthenticationPolicyInterface::class => $iam->policy === 'none'
                ? singleton(static fn(): AuthenticationPolicyInterface => new AllowAfterIdentificationPolicy())
                : scoped(NewDevicePolicy::class),
            SignInCutoffInterface::class => singleton(static fn(ContainerInterface $c): SignInCutoffInterface => new CacheSignInCutoff(
                self::get($c, CacheInterface::class, $cutoffStore),
                $iam,
                self::clock($c),
            )),
            IdentityRevalidatorInterface::class => scoped(static function (ContainerInterface $c): IdentityRevalidatorInterface {
                if (!$c->has(AccountStandingInterface::class)) {
                    throw new IamException('Bind ' . AccountStandingInterface::class . ': iam asks the application whether an account still stands each time a signed-in identity is revalidated.');
                }

                $revalidator = $c->get(StandingRevalidator::class);

                return $revalidator instanceof StandingRevalidator ? $revalidator : throw new IamException('The container entry ' . StandingRevalidator::class . ' is not one.');
            }),
            AuthenticationEngine::class => scoped(static fn(ContainerInterface $c): AuthenticationEngine => new AuthenticationEngine(
                stages: array_map(static fn(string $stage): AuthenticationStageInterface => self::get($c, self::STAGES[$stage]), $iam->stages),
                policy: self::get($c, AuthenticationPolicyInterface::class),
                store: self::get($c, PendingAuthStoreInterface::class),
                clock: self::clock($c),
                throttle: self::get($c, LoginThrottleInterface::class),
                pendingTries: $iam->signInCodeAttempts,
                cutoff: self::get($c, SignInCutoffInterface::class),
            )),
        ];

        if (interface_exists(WebauthnIdentityProviderInterface::class)) {
            $definitions[WebauthnIdentityProviderInterface::class] = scoped(PasskeyIdentities::class);
        }

        return $definitions;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function get(ContainerInterface $container, string $type, string|null $id = null): object
    {
        $entry = $container->get($id ?? $type);

        return $entry instanceof $type ? $entry : throw new IamException('The container entry ' . ($id ?? $type) . " is not a {$type}.");
    }

    private static function clock(ContainerInterface $container): ClockInterface
    {
        return $container->has(ClockInterface::class) ? self::get($container, ClockInterface::class) : new NativeClock();
    }
}
