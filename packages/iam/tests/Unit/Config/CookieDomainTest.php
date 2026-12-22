<?php

declare(strict_types=1);

/**
 * The remember and device cookies carry the configured domain where they are set and where they are cleared, and a
 * domain iam cannot use is refused when the config is built.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Unit\Config;

use InvalidArgumentException;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Key;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\DeviceCookie;
use PHPdot\Iam\Remember\DatabaseRememberTokenStore;
use PHPdot\Iam\Remember\RememberMe;
use PHPdot\Iam\Tests\Support\InMemorySessionRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

final class CookieDomainTest extends TestCase
{
    private const string DEVICE = '01a1d13d-3514-7cba-b6d9-bacef2bba0b2';

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedDomains(): iterable
    {
        yield 'one label' => ['localhost'];
        yield 'an attribute smuggled in' => ['.example.com; Path=/admin'];
        yield 'a space' => ['.example .com'];
        yield 'a trailing dot' => ['.example.com.'];
        yield 'a label ending in a hyphen' => ['.example-.com'];
    }

    #[Test]
    public function theCookiesCarryTheDomainWhereTheyAreSetAndCleared(): void
    {
        $config = self::secure('.example.com');
        $signer = new Crypto(new CryptoConfig(key: Key::generate()));
        $remember = $this->remember($config);

        self::assertSame(
            '__Secure-device=' . DeviceCookie::value($signer, self::DEVICE) . '; Max-Age=34560000; Domain=.example.com; Path=/; Secure; HttpOnly; SameSite=Lax',
            DeviceCookie::header($signer, $config, self::DEVICE),
        );
        self::assertSame('__Secure-remember=v; Max-Age=2592000; Domain=.example.com; Path=/; Secure; HttpOnly; SameSite=Lax', $remember->header('v'));
        self::assertSame('__Secure-remember=; Max-Age=0; Domain=.example.com; Path=/; Secure; HttpOnly; SameSite=Lax', $remember->clearing());
    }

    #[Test]
    public function withNoDomainTheCookiesStayOnTheHost(): void
    {
        $remember = $this->remember(new IamConfig());

        self::assertSame('__Host-remember=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax', $remember->clearing());
        self::assertSame('Path=/', self::secure('')->cookieScope());
    }

    #[Test]
    public function aHostCookieMayNotCarryADomain(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new IamConfig(cookieDomain: '.example.com');
    }

    #[Test]
    #[DataProvider('refusedDomains')]
    public function aDomainThatIsNotAHostNameIsRefused(string $domain): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::secure($domain);
    }

    #[Test]
    public function aDomainWithoutTheLeadingDotIsAHostName(): void
    {
        self::assertSame('Domain=app.example.com; Path=/', self::secure('app.example.com')->cookieScope());
    }

    private static function secure(string $domain): IamConfig
    {
        return new IamConfig(deviceCookie: '__Secure-device', rememberCookie: '__Secure-remember', cookieDomain: $domain);
    }

    private function remember(IamConfig $config): RememberMe
    {
        return new RememberMe(
            new DatabaseRememberTokenStore(new DatabaseConnection(new SqliteConfig(database: ':memory:')), $config),
            new InMemorySessionRegistry(new NativeClock(), $config),
            $config,
        );
    }
}
