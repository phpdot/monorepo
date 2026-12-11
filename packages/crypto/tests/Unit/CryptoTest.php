<?php

declare(strict_types=1);

/**
 * Sealing and signing for a purpose, and what a key rotation keeps working.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto\Tests\Unit;

use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Contracts\Crypt\SignerInterface;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Crypto;
use PHPdot\Crypto\Exception\DecryptionFailedException;
use PHPdot\Crypto\Exception\InvalidKeyException;
use PHPdot\Crypto\Exception\InvalidPurposeException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

final class CryptoTest extends TestCase
{
    private const string FIRST = 'the-first-key-the-first-key-the-first-key';

    private const string SECOND = 'the-second-key-the-second-key-the-second-key';

    #[Test]
    public function itIsTheCipherAndTheSignerOtherPackagesAskFor(): void
    {
        $crypto = self::crypto(self::FIRST);

        self::assertInstanceOf(CipherInterface::class, $crypto);
        self::assertInstanceOf(SignerInterface::class, $crypto);
    }

    #[Test]
    public function aValueOpensForItsOwnPurposeAndNeverLooksTheSameTwice(): void
    {
        $crypto = self::crypto(self::FIRST);

        $sealed = $crypto->encrypt('a client secret', 'provider.client_secret');

        self::assertSame('a client secret', $crypto->decrypt($sealed, 'provider.client_secret'));
        self::assertSame('a client secret', $crypto->open($sealed, 'provider.client_secret'));
        self::assertNotSame($sealed, $crypto->encrypt('a client secret', 'provider.client_secret'));
        self::assertStringNotContainsString('secret', $sealed);
        self::assertMatchesRegularExpression('/^v1\.1\.[A-Za-z0-9_-]+$/', $sealed);
    }

    #[Test]
    public function anEmptyValueAndBinaryBytesSealAndOpen(): void
    {
        $crypto = self::crypto(self::FIRST);

        self::assertSame('', $crypto->decrypt($crypto->encrypt('', 'p'), 'p'));
        self::assertSame("\x00\xff\x10", $crypto->decrypt($crypto->encrypt("\x00\xff\x10", 'p'), 'p'));
    }

    #[Test]
    public function anotherPurposeAnotherKeyOrATamperedByteOpensNothing(): void
    {
        $crypto = self::crypto(self::FIRST);
        $sealed = $crypto->encrypt('a client secret', 'provider.client_secret');
        $middle = intdiv(strlen($sealed), 2);
        $tampered = substr($sealed, 0, $middle) . ($sealed[$middle] === 'A' ? 'B' : 'A') . substr($sealed, $middle + 1);

        self::assertNull($crypto->open($sealed, 'connection.access_token'));
        self::assertNull(self::crypto('another-key-another-key-another-key')->open($sealed, 'provider.client_secret'));
        self::assertNull($crypto->open($tampered, 'provider.client_secret'), 'a byte in the middle, never the padding');
        self::assertNull($crypto->open('', 'provider.client_secret'));
        self::assertNull($crypto->open('not sealed here', 'provider.client_secret'));
        self::assertNull($crypto->open('v1.1.', 'provider.client_secret'));
        self::assertNull($crypto->open('v1.1.AAAA', 'provider.client_secret'));
        self::assertNull($crypto->open('v1.1.' . str_repeat('A', 80), 'provider.client_secret'));
    }

    #[Test]
    public function aSealedValueCopiedIntoAnotherOwnersRowDoesNotOpen(): void
    {
        $crypto = self::crypto(self::FIRST);
        $sealed = $crypto->encrypt('JBSWY3DPEHPK3PXP', 'two_step.secret:ada');

        self::assertSame('JBSWY3DPEHPK3PXP', $crypto->open($sealed, 'two_step.secret:ada'));
        self::assertNull($crypto->open($sealed, 'two_step.secret:eve'));
    }

    #[Test]
    public function aChangedKeyIdOrVersionOpensNothing(): void
    {
        $crypto = self::crypto(self::SECOND, 2, [1 => self::FIRST, 3 => self::SECOND]);
        $sealed = $crypto->encrypt('a client secret', 'p');
        $body = substr($sealed, strlen('v1.2.'));

        self::assertNull($crypto->open('v1.1.' . $body, 'p'), 'another key');
        self::assertNull($crypto->open('v1.3.' . $body, 'p'), 'the same key under another id');
        self::assertNull($crypto->open('v1.9.' . $body, 'p'), 'a key that is not configured');
        self::assertNull($crypto->open('v2.2.' . $body, 'p'));
        self::assertNull($crypto->open('v1.02.' . $body, 'p'));
        self::assertNull($crypto->open($body, 'p'));
    }

    #[Test]
    public function decryptThrowsWhereOpenGivesNullAndNeverSaysWhy(): void
    {
        $crypto = self::crypto(self::FIRST);
        $sealed = $crypto->encrypt('a client secret', 'provider.client_secret');

        try {
            $crypto->decrypt($sealed, 'connection.access_token');
            self::fail('a value sealed for another purpose opened');
        } catch (DecryptionFailedException $refused) {
            self::assertSame("The value does not open for 'connection.access_token'.", $refused->getMessage());
            self::assertStringNotContainsString($sealed, $refused->getMessage());
        }

        $this->expectException(DecryptionFailedException::class);
        $crypto->decrypt('not sealed here', 'provider.client_secret');
    }

    #[Test]
    public function aRotatedKeyStillOpensAndVerifiesButNeverSealsNorSigns(): void
    {
        $before = self::crypto(self::FIRST);
        $sealed = $before->encrypt('a client secret', 'provider.client_secret');
        $mac = $before->mac('a seed', 'link.reset');

        $after = self::crypto(self::SECOND, 2, [1 => self::FIRST]);

        self::assertSame('a client secret', $after->decrypt($sealed, 'provider.client_secret'));
        self::assertTrue($after->verifies($mac, 'a seed', 'link.reset'));
        self::assertTrue($after->stale($sealed), 'sealed under the old key, to be sealed again');
        self::assertFalse($after->stale($after->encrypt('a client secret', 'provider.client_secret')));
        self::assertStringStartsWith('v1.2.', $after->encrypt('a client secret', 'provider.client_secret'));
        self::assertNotSame($mac, $after->mac('a seed', 'link.reset'), 'new signatures use the current key');

        $alone = self::crypto(self::SECOND, 2);
        self::assertNull($alone->open($sealed, 'provider.client_secret'), 'once rotated out, the old key opens nothing');
        self::assertFalse($alone->verifies($mac, 'a seed', 'link.reset'));
    }

    #[Test]
    public function olderKeysCanBeGivenAsTheTextAnEnvironmentVariableHolds(): void
    {
        $sealed = self::crypto(self::FIRST)->encrypt('a client secret', 'p');

        $after = new Crypto(new CryptoConfig(key: self::SECOND, keyId: 2, older: ' 1:' . self::FIRST . ' , '));

        self::assertSame('a client secret', $after->decrypt($sealed, 'p'));
    }

    #[Test]
    public function whatCannotBeReadAsSealedIsStale(): void
    {
        $crypto = self::crypto(self::FIRST);

        self::assertTrue($crypto->stale(''));
        self::assertTrue($crypto->stale('not sealed here'));
        self::assertTrue($crypto->stale('v1.2.AAAA'));
        self::assertFalse($crypto->stale('v1.1.AAAA'), 'it only reads the key id');
    }

    #[Test]
    public function aSignatureIsTheSameForTheSameDataAndPurposeAndForNothingElse(): void
    {
        $crypto = self::crypto(self::FIRST);

        self::assertSame($crypto->mac('a seed', 'proof.code'), $crypto->mac('a seed', 'proof.code'));
        self::assertNotSame($crypto->mac('a seed', 'proof.code'), $crypto->mac('a seed', 'another.purpose'));
        self::assertNotSame($crypto->mac('a seed', 'proof.code'), $crypto->mac('another seed', 'proof.code'));
        self::assertNotSame($crypto->mac('a seed', 'proof.code'), self::crypto(self::SECOND)->mac('a seed', 'proof.code'));
        self::assertSame(32, strlen($crypto->mac('a seed', 'proof.code')));
    }

    #[Test]
    public function theDeviceCookiesSignatureNeverWorksAsAResetLinks(): void
    {
        $crypto = self::crypto(self::FIRST);
        $device = $crypto->mac('123', 'device');

        self::assertTrue($crypto->verifies($device, '123', 'device'));
        self::assertFalse($crypto->verifies($device, '123', 'reset'));
        self::assertFalse($crypto->verifies($device, '124', 'device'));
        self::assertFalse($crypto->verifies('', '123', 'device'));
        self::assertFalse($crypto->verifies(substr($device, 0, 31), '123', 'device'));
    }

    #[Test]
    public function whereThePurposeEndsAndTheDataBeginsIsNeverAmbiguous(): void
    {
        $crypto = self::crypto(self::FIRST);

        self::assertNotSame($crypto->mac('b:c', 'a'), $crypto->mac('c', 'a:b'));
        self::assertFalse($crypto->verifies($crypto->mac('b:c', 'a'), 'c', 'a:b'));
        self::assertNull($crypto->open($crypto->encrypt('x', 'a.b'), 'a'));
    }

    #[Test]
    public function aSigningKeyNeverOpensAndASealingKeyNeverSigns(): void
    {
        $crypto = self::crypto(self::FIRST);
        $seal = hash_hkdf('sha256', self::FIRST, 32, 'phpdot/crypto v1 seal');
        $sign = hash_hkdf('sha256', self::FIRST, 32, 'phpdot/crypto v1 sign');

        self::assertNotSame($seal, $sign);
        self::assertFalse($crypto->verifies(hash_hmac('sha256', "plain\0" . pack('N', 1) . 'p' . 'data', $seal, true), 'data', 'p'));
        self::assertTrue($crypto->verifies(hash_hmac('sha256', "plain\0" . pack('N', 1) . 'p' . 'data', $sign, true), 'data', 'p'));
    }

    #[Test]
    public function aTimedSignatureVerifiesUntilItExpires(): void
    {
        $crypto = self::crypto(self::FIRST);
        $mac = $crypto->macFor('user=123', 'link.reset', 600, now: 1_000_000);

        self::assertMatchesRegularExpression('/^1000600\.[A-Za-z0-9_-]{43}$/', $mac);
        self::assertTrue($crypto->verifiesStill($mac, 'user=123', 'link.reset', now: 1_000_000));
        self::assertTrue($crypto->verifiesStill($mac, 'user=123', 'link.reset', now: 1_000_599));
        self::assertFalse($crypto->verifiesStill($mac, 'user=123', 'link.reset', now: 1_000_600));
        self::assertFalse($crypto->verifiesStill($mac, 'user=124', 'link.reset', now: 1_000_000));
        self::assertFalse($crypto->verifiesStill($mac, 'user=123', 'link.confirm', now: 1_000_000));
    }

    #[Test]
    public function aTimedSignaturesExpiryCannotBePushedBack(): void
    {
        $crypto = self::crypto(self::FIRST);
        $mac = $crypto->macFor('user=123', 'link.reset', 600, now: 1_000_000);
        $dot = strpos($mac, '.');
        $later = '9999999999' . substr($mac, $dot === false ? 0 : $dot);

        self::assertFalse($crypto->verifiesStill($later, 'user=123', 'link.reset', now: 1_000_700));
        self::assertFalse($crypto->verifiesStill('', 'user=123', 'link.reset'));
        self::assertFalse($crypto->verifiesStill('1000600.short', 'user=123', 'link.reset', now: 1_000_000));
        self::assertFalse($crypto->verifiesStill(sodium_bin2base64($crypto->mac('user=123', 'link.reset'), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), 'user=123', 'link.reset'));
    }

    #[Test]
    public function aPlainSignatureIsNeverATimedOneNorATimedOneAPlainOne(): void
    {
        $crypto = self::crypto(self::FIRST);
        $encode = static fn(string $raw): string => sodium_bin2base64($raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

        $forged = '9999999999.' . $encode($crypto->mac('9999999999|user=123', 'link.reset'));
        self::assertFalse($crypto->verifiesStill($forged, 'user=123', 'link.reset', now: 1_000_000), 'a plain signature over "expiry|data" is not a timed one');

        $timed = $crypto->macFor('user=123', 'link.reset', 600, now: 1_000_000);
        $raw = sodium_base642bin(substr($timed, strlen('1000600.')), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        self::assertFalse($crypto->verifies($raw, '1000600|user=123', 'link.reset'), 'a timed signature is not a plain one over "expiry|data"');
        self::assertFalse($crypto->verifies($raw, 'user=123', 'link.reset'));

        $shifted = $crypto->macFor('0|x', 'p', 600, now: 1_000_000);
        self::assertFalse($crypto->verifiesStill('10006000' . substr($shifted, strlen('1000600')), '|x', 'p', now: 1_000_000), 'the expiry and the data never run together');
    }

    #[Test]
    public function aTimedSignatureUsesTheClockWhenNoTimeIsGiven(): void
    {
        $crypto = self::crypto(self::FIRST);

        self::assertTrue($crypto->verifiesStill($crypto->macFor('x', 'p', 60), 'x', 'p'));
        self::assertFalse($crypto->verifiesStill($crypto->macFor('x', 'p', 60, now: time() - 120), 'x', 'p'));
    }

    #[Test]
    public function aTimedSignatureMadeWithAnOlderKeyStillVerifies(): void
    {
        $mac = self::crypto(self::FIRST)->macFor('x', 'p', 600, now: 1_000_000);

        self::assertTrue(self::crypto(self::SECOND, 2, [1 => self::FIRST])->verifiesStill($mac, 'x', 'p', now: 1_000_001));
        self::assertFalse(self::crypto(self::SECOND, 2)->verifiesStill($mac, 'x', 'p', now: 1_000_001));
    }

    #[Test]
    public function nothingIsSealedOrSignedForNoPurpose(): void
    {
        $crypto = self::crypto(self::FIRST);
        $refused = 0;

        foreach ([
            static fn(): mixed => $crypto->encrypt('x', ''),
            static fn(): mixed => $crypto->open('v1.1.AAAA', ''),
            static fn(): mixed => $crypto->open('nonsense', ''),
            static fn(): mixed => $crypto->mac('x', ''),
            static fn(): mixed => $crypto->verifies('x', 'x', ''),
            static fn(): mixed => $crypto->macFor('x', '', 60),
            static fn(): mixed => $crypto->verifiesStill('nonsense', 'x', ''),
        ] as $attempt) {
            try {
                $attempt();
            } catch (InvalidPurposeException) {
                $refused++;
            }
        }

        self::assertSame(7, $refused);
    }

    #[Test]
    public function nothingIsSealedWithoutAKey(): void
    {
        $this->expectException(InvalidKeyException::class);
        $this->expectExceptionMessage('Nothing can be sealed or signed without a key');

        new Crypto(new CryptoConfig());
    }

    #[Test]
    public function aShortKeyIsRefusedAndNeverShown(): void
    {
        foreach ([
            static fn(): Crypto => new Crypto(new CryptoConfig(key: 'too-short-a-key')),
            static fn(): Crypto => new Crypto(new CryptoConfig(key: self::FIRST, keyId: 2, older: [1 => 'too-short-a-key'])),
            static fn(): Crypto => new Crypto(new CryptoConfig(key: self::FIRST, keyId: 2, older: '1:too-short-a-key')),
        ] as $build) {
            try {
                $build();
                self::fail('a short key was accepted');
            } catch (InvalidKeyException $refused) {
                self::assertStringContainsString('too short', $refused->getMessage());
                self::assertStringNotContainsString('too-short-a-key', $refused->getMessage());
                self::assertStringNotContainsString('too-short-a-key', $refused->getTraceAsString());
            }
        }
    }

    #[Test]
    public function keyIdsAreOwnAndInRange(): void
    {
        foreach ([
            static fn(): Crypto => self::crypto(self::FIRST, 1, [1 => self::SECOND]),
            static fn(): Crypto => self::crypto(self::FIRST, 0),
            static fn(): Crypto => self::crypto(self::FIRST, 1, [-2 => self::SECOND]),
            static fn(): Crypto => self::crypto(self::FIRST, 1_000_000_000),
            static fn(): Crypto => new Crypto(new CryptoConfig(key: self::FIRST, keyId: 2, older: self::SECOND)),
            static fn(): Crypto => new Crypto(new CryptoConfig(key: self::FIRST, keyId: 3, older: '1:' . self::SECOND . ',1:' . self::SECOND)),
        ] as $build) {
            try {
                $build();
                self::fail('a wrong key id was accepted');
            } catch (Throwable $refused) {
                self::assertInstanceOf(InvalidKeyException::class, $refused);
            }
        }
    }

    /**
     * @param array<int, string> $older
     */
    private static function crypto(string $key, int $id = 1, array $older = []): Crypto
    {
        return new Crypto(new CryptoConfig(key: $key, keyId: $id, older: $older));
    }
}
