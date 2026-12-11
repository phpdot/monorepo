<?php

declare(strict_types=1);

/**
 * Fetching an issuer's keys, signing keys, and writing public keys as JWKs.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\Tests\Unit;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPdot\Jwt\Exception\InvalidKeyException;
use PHPdot\Jwt\Jwk;
use PHPdot\Jwt\KeySet\RemoteKeySet;
use PHPdot\Jwt\KeySet\StaticKeySet;
use PHPdot\Jwt\Tests\Support\ArrayCache;
use PHPdot\Jwt\Tests\Support\FakeHttp;
use PHPdot\Jwt\Tests\Support\Keys;
use PHPdot\Jwt\TokenSigner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class KeysTest extends TestCase
{
    private const string URL = 'https://issuer.example/keys';

    #[Test]
    public function theIssuersKeysAreFetchedOnceAndKept(): void
    {
        $http = new FakeHttp([[200, self::document('k1')]]);
        $keys = new RemoteKeySet($http, new Psr17Factory(), self::URL);

        $first = array_keys($keys->keys());
        $second = array_keys($keys->keys());

        self::assertSame(['k1'], $first);
        self::assertSame(['k1'], $second);
        self::assertCount(1, $http->asked);
        self::assertSame('GET', $http->asked[0]->getMethod());
        self::assertSame(self::URL, (string) $http->asked[0]->getUri());
    }

    #[Test]
    public function anUnknownKeyIdNeverTurnsIntoAStreamOfRequests(): void
    {
        $http = new FakeHttp([[200, self::document('k1')], [200, self::document('k1', 'k2')]]);
        $keys = new RemoteKeySet($http, new Psr17Factory(), self::URL);
        $keys->keys();

        for ($i = 0; $i < 50; $i++) {
            self::assertSame(['k1'], array_keys($keys->keys(fresh: true)), 'asked a moment ago: the floor holds');
        }

        self::assertCount(1, $http->asked);
    }

    #[Test]
    public function pastTheFloorAFreshAskFetchesTheRotatedKeys(): void
    {
        $http = new FakeHttp([[200, self::document('k1')], [200, self::document('k2')]]);
        $keys = new RemoteKeySet($http, new Psr17Factory(), self::URL, floorSeconds: 0);
        $keys->keys();

        self::assertSame(['k2'], array_keys($keys->keys(fresh: true)));
        self::assertCount(2, $http->asked);
    }

    #[Test]
    public function keysPastTheirTimeAreFetchedAgain(): void
    {
        $http = new FakeHttp([[200, self::document('k1')], [200, self::document('k2')]]);
        $keys = new RemoteKeySet($http, new Psr17Factory(), self::URL, keepSeconds: 0, floorSeconds: 0);

        $keys->keys();

        self::assertSame(['k2'], array_keys($keys->keys()));
    }

    #[Test]
    public function anIssuerThatCannotBeReachedLeavesTheKeysAlreadyHeld(): void
    {
        foreach ([null, [500, 'down'], [200, 'not json'], [200, '{"keys":[]}'], [200, '{"keys":[{"kty":"RSA"}]}'], [200, str_repeat(' ', 300000)]] as $failure) {
            $http = new FakeHttp([[200, self::document('k1')], $failure]);
            $keys = new RemoteKeySet($http, new Psr17Factory(), self::URL, keepSeconds: 0, floorSeconds: 0);
            $keys->keys();

            self::assertSame(['k1'], array_keys($keys->keys(fresh: true)));
        }

        self::assertSame([], new RemoteKeySet(new FakeHttp([null]), new Psr17Factory(), self::URL)->keys(), 'nothing was ever fetched');
    }

    #[Test]
    public function anIssuerThatFailsIsNotAskedAgainBeforeTheFloorWhateverAsks(): void
    {
        $away = new FakeHttp([null]);
        $keys = new RemoteKeySet($away, new Psr17Factory(), self::URL);

        for ($i = 0; $i < 20; $i++) {
            self::assertSame([], $keys->keys());
            self::assertSame([], $keys->keys(fresh: true));
        }

        self::assertCount(1, $away->asked, 'nothing held and the issuer away: one attempt per floor');

        $stale = new FakeHttp([[200, self::document('k1')], [500, 'down']]);
        $keys = new RemoteKeySet($stale, new Psr17Factory(), self::URL, keepSeconds: 0);

        for ($i = 0; $i < 20; $i++) {
            self::assertSame(['k1'], array_keys($keys->keys()));
            self::assertSame(['k1'], array_keys($keys->keys(fresh: true)));
        }

        self::assertCount(1, $stale->asked, 'keys past their time and the floor not over');

        $cache = new ArrayCache();
        $shared = new FakeHttp([null]);

        for ($i = 0; $i < 20; $i++) {
            self::assertSame([], new RemoteKeySet($shared, new Psr17Factory(), self::URL, $cache)->keys(fresh: true));
        }

        self::assertCount(1, $shared->asked, 'the attempt is remembered in the shared cache, not only in one object');
    }

    #[Test]
    public function aBodyThatArrivesInPiecesIsReadWhole(): void
    {
        $http = new FakeHttp([[200, self::document('k1', 'k2', 'k3')]], piece: 7);

        self::assertSame(['k1', 'k2', 'k3'], array_keys(new RemoteKeySet($http, new Psr17Factory(), self::URL)->keys()));
    }

    #[Test]
    public function aSharedCacheSparesTheOtherProcessesTheFetch(): void
    {
        $cache = new ArrayCache();
        $http = new FakeHttp([[200, self::document('k1')]]);
        new RemoteKeySet($http, new Psr17Factory(), self::URL, $cache)->keys();

        $second = new FakeHttp([null]);

        self::assertSame(['k1'], array_keys(new RemoteKeySet($second, new Psr17Factory(), self::URL, $cache)->keys()));
        self::assertSame([], $second->asked);
        self::assertStringNotContainsString('issuer.example', implode(',', array_keys($cache->values)));
    }

    #[Test]
    public function aKeySetIsFetchedOverHttpsOnly(): void
    {
        foreach (['http://issuer.example/keys', 'issuer.example/keys', '', 'https://issuer.example/ keys', 'file:///etc/passwd'] as $url) {
            try {
                new RemoteKeySet(new FakeHttp([]), new Psr17Factory(), $url);
                self::fail($url . ' was accepted');
            } catch (InvalidKeyException $refused) {
                self::assertSame('A key set is fetched over https only.', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aStaticSetReadsADocumentOrAListAndLeavesOutWhatHasNoId(): void
    {
        $jwk = Jwk::fromPublicKey(Keys::rsa()['public'], 'RS256', 'k1');

        self::assertSame(['k1'], array_keys(new StaticKeySet(['keys' => [$jwk, ['kty' => 'RSA'], 'nonsense', ['kid' => '']]])->keys()));
        self::assertSame(['k1'], array_keys(new StaticKeySet([$jwk])->keys(fresh: true)));
        self::assertSame([], new StaticKeySet(['keys' => 'nonsense'])->keys());
    }

    #[Test]
    public function aPublicKeyIsWrittenAsAJwkWithoutAnythingPrivate(): void
    {
        $rsa = Jwk::fromPublicKey(Keys::rsa()['public'], 'RS256', 'k1');
        $ec = Jwk::fromPublicKey(Keys::ec()['public'], 'ES256', 'k2');
        $ed = Jwk::fromPublicKey(Keys::ed()['public'], 'EdDSA', 'k3');

        self::assertSame(['kty', 'use', 'alg', 'kid', 'n', 'e'], array_keys($rsa));
        self::assertSame(['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => 'k1'], array_slice($rsa, 0, 4));
        self::assertSame('AQAB', $rsa['e']);
        self::assertSame(['kty', 'use', 'alg', 'kid', 'crv', 'x', 'y'], array_keys($ec));
        self::assertSame('P-256', $ec['crv']);
        self::assertSame(43, strlen($ec['x']));
        self::assertSame(43, strlen($ec['y']));
        self::assertSame(['kty', 'use', 'alg', 'kid', 'crv', 'x'], array_keys($ed));
        self::assertSame('Ed25519', $ed['crv']);
        self::assertSame(['keys' => [$rsa, $ec]], Jwk::set([$rsa, $ec]));
    }

    #[Test]
    public function aKeyThatIsNotAPublicKeyForItsAlgorithmIsRefusedAndNeverShown(): void
    {
        foreach ([
            static fn(): array => Jwk::fromPublicKey(Keys::rsa()['private'], 'RS256', 'k1'),
            static fn(): array => Jwk::fromPublicKey(Keys::rsa()['public'], 'ES256', 'k1'),
            static fn(): array => Jwk::fromPublicKey(Keys::ec()['public'], 'RS256', 'k1'),
            static fn(): array => Jwk::fromPublicKey(Keys::ec()['public'], 'ES384', 'k1'),
            static fn(): array => Jwk::fromPublicKey(Keys::ed()['private'], 'EdDSA', 'k1'),
            static fn(): array => Jwk::fromPublicKey('nonsense', 'RS256', 'k1'),
            static fn(): array => Jwk::fromPublicKey(Keys::rsa()['public'], 'HS256', 'k1'),
            static fn(): array => Jwk::fromPublicKey(Keys::rsa()['public'], 'RS256', ''),
        ] as $write) {
            try {
                $write();
                self::fail('an unusable key was written');
            } catch (InvalidKeyException $refused) {
                self::assertStringNotContainsString('BEGIN', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aSignerNeedsAPrivateKeyOfItsAlgorithmAndAnId(): void
    {
        foreach ([
            static fn(): TokenSigner => new TokenSigner(Keys::rsa()['public'], 'RS256', 'k1'),
            static fn(): TokenSigner => new TokenSigner(Keys::rsa()['private'], 'ES256', 'k1'),
            static fn(): TokenSigner => new TokenSigner(Keys::ec()['private'], 'RS256', 'k1'),
            static fn(): TokenSigner => new TokenSigner(Keys::ec('p384', 'secp384r1')['private'], 'ES256', 'k1'),
            static fn(): TokenSigner => new TokenSigner(Keys::rsa('weak', 1024)['private'], 'RS256', 'k1'),
            static fn(): TokenSigner => new TokenSigner(Keys::ed()['public'], 'EdDSA', 'k1'),
            static fn(): TokenSigner => new TokenSigner('nonsense', 'EdDSA', 'k1'),
            static fn(): TokenSigner => new TokenSigner(Keys::rsa()['private'], 'HS256', 'k1'),
            static fn(): TokenSigner => new TokenSigner(Keys::rsa()['private'], 'RS256', ''),
        ] as $build) {
            try {
                $build();
                self::fail('an unusable signing key was accepted');
            } catch (InvalidKeyException $refused) {
                self::assertStringNotContainsString('BEGIN', $refused->getMessage());
                self::assertStringNotContainsString('BEGIN', $refused->getTraceAsString());
            }
        }
    }

    #[Test]
    public function aSignedTokenNamesItsKeyAndAlgorithm(): void
    {
        $token = new TokenSigner(Keys::ec()['private'], 'ES256', 'key-2026')->sign(['iss' => 'team', 'exp' => time() + 60]);
        $header = json_decode((string) base64_decode(strtr(explode('.', $token)[0], '-_', '+/'), true), true);

        self::assertSame(['typ' => 'JWT', 'alg' => 'ES256', 'kid' => 'key-2026'], $header);
    }

    private static function document(string ...$ids): string
    {
        return (string) json_encode(Jwk::set(array_map(
            static fn(string $id): array => Jwk::fromPublicKey(Keys::rsa()['public'], 'RS256', $id),
            array_values($ids),
        )));
    }
}
