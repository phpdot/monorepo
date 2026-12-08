<?php

declare(strict_types=1);

/**
 * Seals and signs values, each for one purpose: what is sealed or signed for one use is never
 * accepted for another, as if every use had its own key.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Crypto;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Contracts\Crypt\SignerInterface;
use PHPdot\Crypto\Config\CryptoConfig;
use PHPdot\Crypto\Exception\DecryptionFailedException;
use PHPdot\Crypto\Exception\InvalidKeyException;
use PHPdot\Crypto\Exception\InvalidPurposeException;
use SensitiveParameter;
use SodiumException;

#[Singleton]
#[Binds(CipherInterface::class)]
#[Binds(SignerInterface::class)]
final readonly class Crypto implements CipherInterface, SignerInterface
{
    private const string VERSION = 'v1';

    private const string SEALED = '/^v1\.([1-9][0-9]{0,8})\.([A-Za-z0-9_-]+)$/D';

    private const string TIMED = '/^([1-9][0-9]{0,11})\.([A-Za-z0-9_-]{43})$/D';

    private const string PLAIN = 'plain';

    private const string TIMED_UNTIL = 'until:';

    private Keyring $keys;

    /**
     * @throws InvalidKeyException When the configured keys cannot be used
     */
    public function __construct(CryptoConfig $config)
    {
        $this->keys = new Keyring(
            $config->key,
            $config->keyId,
            is_string($config->older) ? Keyring::parse($config->older) : $config->older,
        );
    }

    /**
     * The value sealed with the current key: "v1.{key id}.{sealed}". Sealing the same value
     * twice never gives the same text.
     *
     * @throws InvalidPurposeException When the purpose is empty
     */
    public function encrypt(#[SensitiveParameter] string $plain, string $purpose): string
    {
        $id = $this->keys->currentId;
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, self::bound($id, $purpose), $nonce, $this->keys->sealing());

        return self::VERSION . '.' . $id . '.' . sodium_bin2base64($nonce . $sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /**
     * The value that was sealed for this purpose.
     *
     * @throws DecryptionFailedException When it was changed, sealed for another purpose, or its key is gone
     * @throws InvalidPurposeException When the purpose is empty
     */
    public function decrypt(string $sealed, string $purpose): string
    {
        return $this->open($sealed, $purpose) ?? throw DecryptionFailedException::forPurpose($purpose);
    }

    /**
     * The value that was sealed for this purpose, or null when it does not open.
     *
     * @throws InvalidPurposeException When the purpose is empty
     */
    public function open(string $sealed, string $purpose): string|null
    {
        if (preg_match(self::SEALED, $sealed, $parts) !== 1) {
            self::bound(0, $purpose);

            return null;
        }

        $id = (int) $parts[1];
        $key = $this->keys->opening($id);
        $bound = self::bound($id, $purpose);

        try {
            $raw = sodium_base642bin($parts[2], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            return null;
        }

        $nonce = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

        if ($key === null || strlen($raw) < $nonce + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            return null;
        }

        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $nonce), $bound, substr($raw, 0, $nonce), $key);

        return $plain === false ? null : $plain;
    }

    /**
     * Whether the value was sealed with anything but the current key, and should be sealed
     * again. It says nothing about whether the value opens.
     */
    public function stale(string $sealed): bool
    {
        return preg_match(self::SEALED, $sealed, $parts) !== 1 || (int) $parts[1] !== $this->keys->currentId;
    }

    /**
     * The signature of the data for this purpose: 32 raw bytes, made with the current key.
     *
     * @throws InvalidPurposeException When the purpose is empty
     */
    public function mac(string $data, string $purpose): string
    {
        return hash_hmac('sha256', self::signed(self::PLAIN, $data, $purpose), $this->keys->signing(), true);
    }

    /**
     * Whether the signature is this data's for this purpose, under the current key or an older
     * one. Every key is tried, however early one matches.
     *
     * @throws InvalidPurposeException When the purpose is empty
     */
    public function verifies(string $mac, string $data, string $purpose): bool
    {
        return $this->matches($mac, self::signed(self::PLAIN, $data, $purpose));
    }

    /**
     * A signature that stops verifying after so many seconds, safe in a link:
     * "{expires at}.{signature}".
     *
     * @param string $data
     * @param string $purpose
     * @param int $seconds How long it stays valid
     * @param int|null $now The current time as a Unix timestamp; the clock when null
     *
     * @throws InvalidPurposeException When the purpose is empty
     */
    public function macFor(string $data, string $purpose, int $seconds, int|null $now = null): string
    {
        $expires = ($now ?? time()) + max(1, $seconds);

        $mac = hash_hmac('sha256', self::signed(self::TIMED_UNTIL . $expires, $data, $purpose), $this->keys->signing(), true);

        return $expires . '.' . sodium_bin2base64($mac, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /**
     * Whether a signature made by macFor() is this data's for this purpose and has not expired.
     *
     * @param string $mac
     * @param string $data
     * @param string $purpose
     * @param int|null $now The current time as a Unix timestamp; the clock when null
     *
     * @throws InvalidPurposeException When the purpose is empty
     */
    public function verifiesStill(string $mac, string $data, string $purpose, int|null $now = null): bool
    {
        if (preg_match(self::TIMED, $mac, $parts) !== 1) {
            self::signed(self::PLAIN, $data, $purpose);

            return false;
        }

        try {
            $raw = sodium_base642bin($parts[2], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            return false;
        }

        return $this->matches($raw, self::signed(self::TIMED_UNTIL . $parts[1], $data, $purpose)) && (int) $parts[1] > ($now ?? time());
    }

    /**
     * Whether the signature is this text's under any key. Every key is tried, however early one
     * matches.
     */
    private function matches(string $mac, string $signed): bool
    {
        $right = false;

        foreach ($this->keys->verifying() as $key) {
            $right = hash_equals(hash_hmac('sha256', $signed, $key, true), $mac) || $right;
        }

        return $right;
    }

    private static function bound(int $id, string $purpose): string
    {
        if ($purpose === '') {
            throw InvalidPurposeException::empty();
        }

        return self::VERSION . '.' . $id . '.' . $purpose;
    }

    /**
     * What is signed: the kind of signature, then the purpose with its length, then the data.
     * The kind ends at a zero byte, so a plain signature is never a timed one, and a timed one
     * carries its expiry apart from the data.
     */
    private static function signed(string $kind, string $data, string $purpose): string
    {
        if ($purpose === '') {
            throw InvalidPurposeException::empty();
        }

        return $kind . "\0" . pack('N', strlen($purpose)) . $purpose . $data;
    }
}
