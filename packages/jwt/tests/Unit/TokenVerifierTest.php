<?php

declare(strict_types=1);

/**
 * Which tokens are accepted: signature, algorithm, key and claims.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\Tests\Unit;

use Firebase\JWT\JWT;
use PHPdot\Jwt\Contract\KeySourceInterface;
use PHPdot\Jwt\Exception\InvalidKeyException;
use PHPdot\Jwt\Exception\InvalidTokenException;
use PHPdot\Jwt\Expectation;
use PHPdot\Jwt\Jwk;
use PHPdot\Jwt\KeySet\StaticKeySet;
use PHPdot\Jwt\Tests\Support\Keys;
use PHPdot\Jwt\TokenSigner;
use PHPdot\Jwt\TokenVerifier;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TokenVerifierTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private const array CLAIMS = [
        'iss' => 'https://issuer.example',
        'aud' => 'client-1',
        'sub' => 'user-7',
        'exp' => self::NOW + 600,
        'nonce' => 'n-0S6_WzA2Mj',
    ];

    #[Test]
    public function aTokenSignedByTheIssuerIsAcceptedWithEachAlgorithm(): void
    {
        foreach ([['RS256', Keys::rsa()], ['ES256', Keys::ec()], ['EdDSA', Keys::ed()]] as [$algorithm, $pair]) {
            $token = new TokenSigner($pair['private'], $algorithm, 'k1')->sign(self::CLAIMS);
            $verifier = new TokenVerifier(new StaticKeySet([Jwk::fromPublicKey($pair['public'], $algorithm, 'k1')]), [$algorithm]);

            self::assertSame('user-7', $verifier->verify($token, self::expected(), self::NOW)['sub'], $algorithm);
        }
    }

    #[Test]
    public function aTokenSignedWithAnotherKeyOrChangedAfterSigningIsRefused(): void
    {
        $verifier = self::verifier();
        $forged = new TokenSigner(Keys::rsa('another')['private'], 'RS256', 'k1')->sign(self::CLAIMS);
        [$head, , $signature] = explode('.', self::token());
        $changed = $head . '.' . JWT::urlsafeB64Encode((string) json_encode(['sub' => 'user-1'] + self::CLAIMS)) . '.' . $signature;

        self::assertSame('its signature or its dates do not stand', self::refused($verifier, $forged));
        self::assertSame('its signature or its dates do not stand', self::refused($verifier, $changed));
    }

    #[Test]
    public function aTokenCannotChooseHowItIsVerified(): void
    {
        $public = Keys::rsa()['public'];
        $verifier = self::verifier();
        $sharedSecret = JWT::encode(self::CLAIMS, $public, 'HS256', 'k1');
        $unsigned = JWT::urlsafeB64Encode('{"alg":"none","kid":"k1","typ":"JWT"}') . '.' . JWT::urlsafeB64Encode((string) json_encode(self::CLAIMS)) . '.';
        $otherFamily = new TokenSigner(Keys::ec()['private'], 'ES256', 'k1')->sign(self::CLAIMS);

        self::assertSame('its algorithm is not allowed', self::refused($verifier, $sharedSecret), 'the public key used as a shared secret');
        self::assertSame('its algorithm is not allowed', self::refused($verifier, $unsigned));
        self::assertSame('its algorithm is not allowed', self::refused($verifier, $otherFamily));

        $both = new TokenVerifier(new StaticKeySet([Jwk::fromPublicKey($public, 'RS256', 'k1')]), ['RS256', 'ES256', 'RS512']);
        self::assertSame('its key is not for that algorithm', self::refused($both, $otherFamily), 'an allowed algorithm, but not this key\'s kind');
        self::assertSame('its key is not for that algorithm', self::refused($both, JWT::encode(self::CLAIMS, Keys::rsa()['private'], 'RS512', 'k1')), 'the key says RS256');
    }

    #[Test]
    public function aVerifierOnlyAllowsAlgorithmsItCanCheckWithAPublicKey(): void
    {
        foreach ([[], ['HS256'], ['none'], ['RS256', 'HS512']] as $algorithms) {
            try {
                new TokenVerifier(new StaticKeySet([]), $algorithms);
                self::fail('an unusable allow-list was accepted');
            } catch (InvalidKeyException $refused) {
                self::assertNotSame('', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aKeyMeantForEncryptionNeverVerifies(): void
    {
        $jwk = ['use' => 'enc'] + Jwk::fromPublicKey(Keys::rsa()['public'], 'RS256', 'k1');

        self::assertSame('its key is not for that algorithm', self::refused(new TokenVerifier(new StaticKeySet([$jwk]), ['RS256']), self::token()));
    }

    #[Test]
    public function theIssuerMustBeOneOfThoseExpected(): void
    {
        $verifier = self::verifier();

        self::assertSame('its issuer is not the expected one', self::refused($verifier, self::token(['iss' => 'https://evil.example'])));
        self::assertSame('its issuer is not the expected one', self::refused($verifier, self::token(['iss' => null])));
        self::assertSame('user-7', $verifier->verify(self::token(['iss' => 'issuer.example']), new Expectation(['https://issuer.example', 'issuer.example'], 'client-1'), self::NOW)['sub'], 'an issuer that writes itself two ways');
    }

    #[Test]
    public function anIssuerWithOneAddressPerTenantIsReadWithTheTenantTheTokenNames(): void
    {
        $verifier = self::verifier();
        $expected = new Expectation(['https://login.example/{tid}/v2.0'], 'client-1');
        $token = static fn(mixed $tenant, string $issuer): string => self::token(['iss' => $issuer, 'tid' => $tenant, 'nonce' => null]);

        self::assertSame('tenant-9', $verifier->verify($token('tenant-9', 'https://login.example/tenant-9/v2.0'), $expected, self::NOW)['tid']);

        foreach ([['tenant-9', 'https://login.example/tenant-1/v2.0'], [null, 'https://login.example//v2.0'], [null, 'https://login.example/{tid}/v2.0'], ['a/../b', 'https://login.example/a/../b/v2.0'], ['', 'https://login.example//v2.0'], [9, 'https://login.example/9/v2.0']] as [$tenant, $issuer]) {
            try {
                $verifier->verify($token($tenant, $issuer), $expected, self::NOW);
                self::fail('an issuer that is not the tenant\'s own was accepted');
            } catch (InvalidTokenException $refused) {
                self::assertSame('its issuer is not the expected one', $refused->reason);
            }
        }
    }

    #[Test]
    public function theTokenMustBeForThisAudience(): void
    {
        $verifier = self::verifier();

        self::assertSame('it is for another audience', self::refused($verifier, self::token(['aud' => 'client-2'])));
        self::assertSame('it is for another audience', self::refused($verifier, self::token(['aud' => ['client-1', 'client-2']])), 'several audiences and no authorised party');
        self::assertSame('it is for another audience', self::refused($verifier, self::token(['aud' => ['client-1', 'client-2'], 'azp' => 'client-2'])));
        self::assertSame('it is for another audience', self::refused($verifier, self::token(['aud' => null])));
        self::assertSame('user-7', $verifier->verify(self::token(['aud' => ['client-1', 'client-2'], 'azp' => 'client-1']), self::expected(), self::NOW)['sub']);
    }

    #[Test]
    public function theDatesMustStandWithALittleLeewayForTheClocks(): void
    {
        $verifier = self::verifier();

        self::assertSame('user-7', $verifier->verify(self::token(['exp' => self::NOW - 59]), self::expected(), self::NOW)['sub'], 'expired within the leeway');
        self::assertSame('its signature or its dates do not stand', self::refused($verifier, self::token(['exp' => self::NOW - 61])));
        self::assertSame('user-7', $verifier->verify(self::token(['nbf' => self::NOW + 59]), self::expected(), self::NOW)['sub']);
        self::assertSame('its signature or its dates do not stand', self::refused($verifier, self::token(['nbf' => self::NOW + 61])));
        self::assertSame('it has expired or carries no expiry', self::refused($verifier, self::token(['exp' => null])), 'a token without an expiry never stands');
        self::assertSame('it has expired or carries no expiry', self::refused($verifier, self::token(['exp' => (string) (self::NOW + 600)])));
    }

    #[Test]
    public function theNonceMustBeTheOneThatWasSent(): void
    {
        $verifier = self::verifier();

        self::assertSame('its nonce is not the one that was sent', self::refused($verifier, self::token(['nonce' => 'another'])));
        self::assertSame('its nonce is not the one that was sent', self::refused($verifier, self::token(['nonce' => null])));
        self::assertSame('user-7', $verifier->verify(self::token(['nonce' => null]), new Expectation(['https://issuer.example'], 'client-1'), self::NOW)['sub'], 'none was asked for');
    }

    #[Test]
    public function aTokenThatNamesAnUnknownKeyMakesTheSourceAskAgainOnce(): void
    {
        $source = new class implements KeySourceInterface {
            /**
             * @var list<bool>
             */
            public array $asked = [];

            public function keys(bool $fresh = false): array
            {
                $this->asked[] = $fresh;

                return $fresh ? ['k2' => Jwk::fromPublicKey(Keys::rsa()['public'], 'RS256', 'k2')] : [];
            }
        };
        $verifier = new TokenVerifier($source, ['RS256']);

        self::assertSame('user-7', $verifier->verify(new TokenSigner(Keys::rsa()['private'], 'RS256', 'k2')->sign(self::CLAIMS), self::expected(), self::NOW)['sub'], 'the issuer rotated its keys');
        self::assertSame([false, true], $source->asked);
        self::assertSame('its key is not one of the issuer\'s', self::refused($verifier, new TokenSigner(Keys::rsa()['private'], 'RS256', 'k9')->sign(self::CLAIMS)));
    }

    #[Test]
    public function aTokenWithoutAKeyIdIsCheckedAgainstTheOnlyKeyAndRefusedWhenThereAreSeveral(): void
    {
        $token = JWT::encode(self::CLAIMS, Keys::rsa()['private'], 'RS256');
        $one = Jwk::fromPublicKey(Keys::rsa()['public'], 'RS256', 'k1');
        $two = Jwk::fromPublicKey(Keys::rsa('another')['public'], 'RS256', 'k2');

        self::assertSame('user-7', new TokenVerifier(new StaticKeySet([$one]), ['RS256'])->verify($token, self::expected(), self::NOW)['sub']);
        self::assertSame('it names no key', self::refused(new TokenVerifier(new StaticKeySet([$one, $two]), ['RS256']), $token));
        self::assertSame('it names no key', self::refused(new TokenVerifier(new StaticKeySet([]), ['RS256']), $token));
    }

    #[Test]
    public function whatIsNotATokenIsRefusedAndNeverRepeatedInTheReason(): void
    {
        $verifier = self::verifier();

        foreach (['', 'not a token', 'a.b', 'a.b.c.d', '!!!.e30.sig', str_repeat('a', 20000) . '.b.c'] as $nonsense) {
            try {
                $verifier->verify($nonsense, self::expected(), self::NOW);
                self::fail('nonsense was accepted');
            } catch (InvalidTokenException $refused) {
                self::assertSame('it is not a signed token', $refused->reason);
                self::assertStringNotContainsString('not a token', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function verifyingLeavesTheLibrarysClockAsItWas(): void
    {
        JWT::$leeway = 7;
        JWT::$timestamp = 99;

        self::verifier()->verify(self::token(), self::expected(), self::NOW);
        self::refused(self::verifier(), self::token(['exp' => 1]));

        self::assertSame([7, 99], [JWT::$leeway, JWT::$timestamp]);
        JWT::$leeway = 0;
        JWT::$timestamp = null;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private static function token(array $changes = []): string
    {
        return new TokenSigner(Keys::rsa()['private'], 'RS256', 'k1')->sign(array_filter($changes + self::CLAIMS, static fn(mixed $value): bool => $value !== null));
    }

    private static function verifier(): TokenVerifier
    {
        return new TokenVerifier(new StaticKeySet(Jwk::set([Jwk::fromPublicKey(Keys::rsa()['public'], 'RS256', 'k1')])), ['RS256']);
    }

    private static function expected(): Expectation
    {
        return new Expectation(['https://issuer.example'], 'client-1', 'n-0S6_WzA2Mj');
    }

    private static function refused(TokenVerifier $verifier, string $token): string
    {
        try {
            $verifier->verify($token, self::expected(), self::NOW);
        } catch (InvalidTokenException $refused) {
            return $refused->reason;
        }

        return 'accepted';
    }
}
